<?php

namespace App\Livewire\Project\Service;

use App\Actions\Docker\GetContainersStatus;
use App\Actions\Service\RestartServiceApplication;
use App\Actions\Service\StartService;
use App\Actions\Service\StopService;
use App\Enums\ProcessStatus;
use App\Jobs\WatchOdooServiceStartJob;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Support\GpshNotices;
use App\Support\OdooGit;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Spatie\Activitylog\Models\Activity;

class Heading extends Component
{
    use AuthorizesRequests;

    public Service $service;

    public array $parameters;

    public array $query;

    public $isDeploymentProgress = false;

    public $docker_cleanup = true;

    public $title = 'Configuration';

    public function mount()
    {
        $this->authorizeService('view');

        if (str($this->service->status)->contains('running') && is_null($this->service->config_hash) && $this->service->isConfigurationChanged(true)) {
            $this->dispatch('configurationChanged');
        }

        $activity = $this->service->latestProcessActivity();
        $status = data_get($activity, 'properties.status');
        if ($activity && in_array($status, [ProcessStatus::QUEUED->value, ProcessStatus::IN_PROGRESS->value], true)) {
            $this->js("window.dispatchEvent(new CustomEvent('startservice'))");
            $this->dispatch('activityMonitor', $activity->id);
        }
    }

    public function getListeners()
    {
        $teamId = Auth::user()->currentTeam()->id;

        return [
            "echo-private:team.{$teamId},ServiceStatusChanged" => 'checkStatus',
            "echo-private:team.{$teamId},ServiceChecked" => 'serviceChecked',
            'refresh' => '$refresh',
            'envsUpdated' => '$refresh',
        ];
    }

    public function checkStatus()
    {
        $this->authorizeService('view');

        if ($this->service->server->isFunctional()) {
            GetContainersStatus::dispatch($this->service->server);
        } else {
            $this->dispatch('error', __('Server is not functional.'));
        }
    }

    public function manualCheckStatus()
    {
        $this->checkStatus();
    }

    public function serviceChecked()
    {
        $this->authorizeService('view');

        try {
            $this->service->applications->each(function ($application) {
                $application->refresh();
            });
            $this->service->databases->each(function ($database) {
                $database->refresh();
            });
            if (is_null($this->service->config_hash)) {
                $this->service->isConfigurationChanged(true);
            }
            $this->dispatch('configurationChanged');
        } catch (\Exception $e) {
            return handleError($e, $this);
        } finally {
            $this->dispatch('refresh')->self();
        }

    }

    public function checkDeployments()
    {
        $this->authorizeService('view');

        try {
            $activity = $this->service->latestProcessActivity();
            $status = data_get($activity, 'properties.status');
            if ($status === ProcessStatus::QUEUED->value || $status === ProcessStatus::IN_PROGRESS->value) {
                $this->isDeploymentProgress = true;
            } else {
                $this->isDeploymentProgress = false;
            }
        } catch (\Throwable) {
            $this->isDeploymentProgress = false;
        }

        return $this->isDeploymentProgress;
    }

    public function start()
    {
        try {
            $this->authorizeService('deploy');
            // Docker only downloads what is missing. A new version is asked for with "pull latest".
            $activity = StartService::run($this->service);
            $this->js("window.dispatchEvent(new CustomEvent('startservice'))");
            $this->dispatch('activityMonitor', $activity->id);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function forceDeploy()
    {
        try {
            $this->authorizeService('deploy');
            $activities = Activity::where('properties->type_uuid', $this->service->uuid)
                ->where(function ($q) {
                    $q->where('properties->status', ProcessStatus::IN_PROGRESS->value)
                        ->orWhere('properties->status', ProcessStatus::QUEUED->value);
                })->get();
            foreach ($activities as $activity) {
                $activity->properties->status = ProcessStatus::ERROR->value;
                $activity->save();
            }
            $activity = StartService::run($this->service, pullLatestImages: true, stopBeforeStart: true);
            $this->js("window.dispatchEvent(new CustomEvent('startservice'))");
            $this->dispatch('activityMonitor', $activity->id);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function stop()
    {
        try {
            $this->authorizeService('stop');
            StopService::dispatch($this->service, false, $this->docker_cleanup);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    /**
     * Restarts only the Odoo program. The database, the domain and the rest of the configuration are not touched.
     */
    public function quickRestart(): void
    {
        try {
            $this->authorizeService('deploy');
            $this->checkDeployments();
            if ($this->isDeploymentProgress) {
                $this->dispatch('error', __('There is a deployment in progress.'));

                return;
            }
            $odoo = $this->service->applications()->get()
                ->first(fn (ServiceApplication $application): bool => OdooGit::isOdooApplication($application));
            if (! $odoo instanceof ServiceApplication) {
                $this->dispatch('error', __('This service is not an Odoo stack.'));

                return;
            }
            RestartServiceApplication::run($odoo);
            if ($this->service->isConfigurationChanged()) {
                $this->dispatch('info', __('Odoo is restarting, but there are changes that are not applied yet. Use "Apply changes and restart" for them.'));

                return;
            }
            $this->dispatch('success', __('Odoo is restarting. It opens again in a moment.'));
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function restart()
    {
        try {
            $this->authorizeService('deploy');
            $this->checkDeployments();
            if ($this->isDeploymentProgress) {
                $this->dispatch('error', __('There is a deployment in progress.'));

                return;
            }
            $activity = StartService::run($this->service, stopBeforeStart: true);
            $this->notifyOdooRestart($activity);
            $this->js("window.dispatchEvent(new CustomEvent('startservice'))");
            $this->dispatch('activityMonitor', $activity->id);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    public function pullAndRestartEvent()
    {
        try {
            $this->authorizeService('deploy');
            $this->checkDeployments();
            if ($this->isDeploymentProgress) {
                $this->dispatch('error', __('There is a deployment in progress.'));

                return;
            }
            $activity = StartService::run($this->service, pullLatestImages: true, stopBeforeStart: true);
            $this->notifyOdooRestart($activity);
            $this->js("window.dispatchEvent(new CustomEvent('startservice'))");
            $this->dispatch('activityMonitor', $activity->id);
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    private function notifyOdooRestart(mixed $activity): void
    {
        if (! $this->service->supportsOdooJupyter()) {
            return;
        }

        GpshNotices::announceRestarting($this->service);
        $this->dispatch('success', __('The instance started restarting.'));
        if ($activity instanceof Activity) {
            WatchOdooServiceStartJob::dispatch((int) $this->service->id, (int) $activity->id);
        }
    }

    private function authorizeService(string $ability): void
    {
        $this->service = Service::ownedByCurrentTeam()
            ->whereKey($this->service->getKey())
            ->firstOrFail();

        $this->authorize($ability, $this->service);
    }

    public function render()
    {
        return view('livewire.project.service.heading', [
            'checkboxes' => [
                ['id' => 'docker_cleanup', 'label' => __('resource.docker_cleanup')],
            ],
        ]);
    }
}
