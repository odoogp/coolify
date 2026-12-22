<?php

namespace App\Actions\Service;

use App\Models\Application;
use App\Models\OdooEnvironmentBranch;
use App\Models\Service;
use App\Support\OdooOfflinePage;
use Illuminate\Support\Collection;

class DeleteService
{
    public function cleanupRemote(Service $service, bool $deleteVolumes, bool $deleteConnectedNetworks, bool $deleteConfigurations): void
    {
        $server = data_get($service, 'server');
        if ($deleteVolumes && $server->isFunctional()) {
            // Owner Jupyter mounts these volumes, so docker volume rm fails until that container is gone.
            $commands = $service->supportsOdooJupyter() ? ['docker rm -f gpsh-owner-jupyter'] : [];
            foreach ($service->applications()->get() as $application) {
                foreach ($application->persistentStorages()->get() as $storage) {
                    $commands[] = 'docker volume rm -f '.escapeshellarg($storage->name);
                }
            }
            foreach ($service->databases()->get() as $database) {
                foreach ($database->persistentStorages()->get() as $storage) {
                    $commands[] = 'docker volume rm -f '.escapeshellarg($storage->name);
                }
            }
            foreach ($commands as $command) {
                instant_remote_process([$command], $server, false);
            }
        }

        if ($deleteConnectedNetworks) {
            $service->deleteConnectedNetworks();
        }
        if ($deleteConfigurations) {
            $service->deleteConfigurations();
        }
        instant_remote_process(["docker rm -f $service->uuid"], $server, throwError: false);
        $offlinePage = OdooOfflinePage::removeCommand($service);
        if ($offlinePage !== null) {
            instant_remote_process([$offlinePage], $server, throwError: false);
        }
    }

    /**
     * The GitHub modules helper (odoo-addons-<environment>) belongs to the environment's Odoo service.
     * When that service goes and no other Odoo service is left there, unlink and return it so it is deleted too.
     *
     * @return Collection<int, Application>
     */
    public function detachOdooAddons(Service $service): Collection
    {
        if (! $service->supportsOdooJupyter() || $service->environment_id === null) {
            return collect();
        }

        $otherOdoo = Service::query()
            ->where('environment_id', $service->environment_id)
            ->whereKeyNot($service->id)
            ->get()
            ->contains(fn (Service $row): bool => $row->supportsOdooJupyter());
        if ($otherOdoo) {
            return collect();
        }

        OdooEnvironmentBranch::query()
            ->where('environment_id', $service->environment_id)
            ->update(['addons_application_id' => null, 'service_id' => null]);

        return Application::query()
            ->where('environment_id', $service->environment_id)
            ->where('is_odoo_addons', true)
            ->get();
    }

    public function deleteLocal(Service $service): void
    {
        foreach ($service->applications()->get() as $application) {
            $application->forceDelete();
        }
        foreach ($service->databases()->get() as $database) {
            $database->forceDelete();
        }
        foreach ($service->scheduled_tasks as $task) {
            $task->delete();
        }
        $service->environment_variables()->delete();
        $service->tags()->detach();
        $service->forceDelete();
    }
}
