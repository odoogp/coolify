<?php

namespace App\Livewire;

use App\Actions\Service\StartService;
use App\Models\Application;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Support\EnvironmentAccess;
use App\Support\LastBackup;
use App\Support\ResourceOverview;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Collection;
use Livewire\Component;
use Throwable;

class Dashboard extends Component
{
    use AuthorizesRequests;

    public Collection $projects;

    public Collection $servers;

    public Collection $privateKeys;

    public function mount()
    {
        $this->privateKeys = PrivateKey::ownedByCurrentTeamCached();
        $this->servers = EnvironmentAccess::currentUserIsRestricted() ? collect() : Server::ownedByCurrentTeamCached();
        $this->loadProjects();
    }

    /**
     * "Start" from the "Needs attention" list. Services start in place; applications
     * queue a deployment, the same as the Deploy button on their page.
     */
    public function startResource(string $kind, string $uuid): void
    {
        try {
            if ($kind === 'service') {
                $service = Service::ownedByCurrentTeam()->where('uuid', $uuid)->firstOrFail();
                $this->authorize('deploy', $service);
                StartService::run($service);
                $this->dispatch('success', __(':name is starting.', ['name' => ResourceOverview::readableName((string) $service->name, (string) $service->uuid)]));
            } elseif ($kind === 'application') {
                $application = Application::ownedByCurrentTeam()->where('uuid', $uuid)->firstOrFail();
                $this->authorize('deploy', $application);
                $result = queue_application_deployment(
                    application: $application,
                    deployment_uuid: new_public_id(),
                );
                if (in_array($result['status'] ?? null, ['queue_full', 'skipped'], true)) {
                    $this->dispatch('error', (string) ($result['message'] ?? __('The deployment could not be queued.')));

                    return;
                }
                $this->dispatch('success', __(':name is starting.', ['name' => $application->name]));
            }
        } catch (Throwable $e) {
            handleError($e, $this);
        }

        $this->loadProjects();
    }

    public function render()
    {
        $rows = $this->projects->flatMap(fn (Project $project) => ResourceOverview::rows($project));

        $isRestricted = EnvironmentAccess::currentUserIsRestricted();
        $team = currentTeam();

        return view('livewire.dashboard', [
            'showServers' => ! $isRestricted,
            // The current team is cached for an hour; a payment must show right away.
            'planTeam' => ! $isRestricted && $this->canSeePlan($team) ? Team::query()->with('getodooPlan')->find($team->id) : null,
            // Backups name things from every environment, so a limited member does not see them.
            'showBackup' => ! $isRestricted,
            'lastBackup' => ! $isRestricted && $team instanceof Team ? LastBackup::for($team) : null,
            'resourceRows' => $rows,
            'resourceRowsByProject' => $this->projects->mapWithKeys(fn (Project $project) => [
                $project->id => ResourceOverview::rows($project),
            ]),
        ]);
    }

    /**
     * Same people who can open Billing.
     */
    private function canSeePlan(?Team $team): bool
    {
        return $team instanceof Team
            && $team->isGetOdooPlanTeam()
            && (auth()->user()?->isAdmin() || auth()->user()?->canAddServers());
    }

    private function loadProjects(): void
    {
        $this->projects = Project::ownedByCurrentTeam()
            ->with(ResourceOverview::eagerLoads())
            ->withCount([
                'applications' => fn ($query) => $query->withoutOdooAddons(),
                'services',
                'postgresqls',
                'redis',
                'keydbs',
                'dragonflies',
                'clickhouses',
                'mongodbs',
                'mysqls',
                'mariadbs',
            ])
            ->get();
    }
}
