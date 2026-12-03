<?php

namespace App\Jobs;

use App\Models\Service;
use App\Support\OdooMonitor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * After a GetCloud update, swaps the monitor of a running Odoo (Beszel, or an older
 * Resources build) for the current Resources container. Only that container is
 * recreated: Odoo keeps running and nobody is signed out.
 */
class UpgradeOdooMonitorJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $serviceId) {}

    public function uniqueId(): string
    {
        return (string) $this->serviceId;
    }

    /**
     * Queue one job per running Odoo whose monitor is not the current build.
     */
    public static function dispatchForOutdated(): int
    {
        $queued = 0;
        Service::query()
            ->where('docker_compose_raw', 'like', '%odoo%')
            ->chunkById(100, function ($services) use (&$queued): void {
                foreach ($services as $service) {
                    if (self::needsUpgrade($service) && self::isRunning($service)) {
                        self::dispatch($service->id);
                        $queued++;
                    }
                }
            });

        return $queued;
    }

    public static function needsUpgrade(Service $service): bool
    {
        if (! $service->supportsOdooJupyter() || OdooMonitor::script() === '') {
            return false;
        }
        try {
            $compose = Yaml::parse((string) $service->docker_compose);
        } catch (Throwable) {
            return false;
        }
        $monitor = data_get($compose, 'services.'.OdooMonitor::SERVICE_NAME);
        if (! is_array($monitor)) {
            return false;
        }

        return data_get($monitor, 'command.0') !== OdooMonitor::script();
    }

    public function handle(): void
    {
        $service = Service::query()->find($this->serviceId);
        if (! $service instanceof Service || ! self::needsUpgrade($service) || ! self::isRunning($service)) {
            return;
        }
        $server = $service->server;
        if ($server === null || ! $server->isFunctional()) {
            return;
        }

        $service->parse();
        $service->saveComposeConfigs();
        $service->isConfigurationChanged(save: true);
        instant_remote_process([
            "touch {$service->workdir()}/.env",
            self::recreateCommand($service),
            coolifyProxyNetworkConnectCommand($service->uuid, $server),
        ], $server);
    }

    /**
     * Recreate the monitor alone: --no-deps keeps Odoo and PostgreSQL untouched.
     */
    public static function recreateCommand(Service $service): string
    {
        $workdir = $service->workdir();

        return "docker compose --project-directory {$workdir} -f {$workdir}/docker-compose.yml --project-name {$service->uuid} up -d --no-deps --force-recreate ".OdooMonitor::SERVICE_NAME;
    }

    private static function isRunning(Service $service): bool
    {
        return str_contains(strtolower((string) $service->status), 'running');
    }
}
