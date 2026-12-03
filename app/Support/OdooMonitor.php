<?php

namespace App\Support;

use App\Models\Service;
use App\Models\ServiceApplication;
use Symfony\Component\Yaml\Yaml;

/**
 * GetCloud Resources for one Odoo branch: a small container that samples CPU, memory and
 * volume sizes of that stack only and keeps the history. It is not published: it listens on
 * 127.0.0.1 inside its container, GetCloud reads the report with docker exec, and the page
 * lives at GetCloud's own address, so neither the server IP nor the Odoo domain shows.
 */
class OdooMonitor
{
    public const SERVICE_NAME = 'monitor';

    public const RANGES = ['1h', '24h', '7d'];

    public static function inject(string $compose, string $project): string
    {
        if (preg_match('/^[A-Za-z0-9]+$/', $project) !== 1) {
            return $compose;
        }

        try {
            $yaml = Yaml::parse($compose);
        } catch (\Throwable) {
            return $compose;
        }
        if (! is_array($yaml) || ! OdooJupyter::isOdooCompose($compose)) {
            return $compose;
        }

        $services = $yaml['services'] ?? null;
        if (! is_array($services)) {
            return $compose;
        }
        $script = self::script();
        if ($script === '') {
            // Program missing from this build: keep whatever monitor the stack already has.
            return $compose;
        }
        $command = (string) data_get($services, self::SERVICE_NAME.'.command.0', '');
        $volumes = $yaml['volumes'] ?? [];
        // A changed monitor.py rewrites the command, so updates roll out on the next start.
        if (
            $command === $script
            && ! isset($services['beszelagent'])
            && ! isset($services['beszelfilter'])
            && is_array($volumes) && ! array_key_exists('beszel-data', $volumes)
        ) {
            return $compose;
        }

        unset($services['cadvisor'], $services['prometheus'], $services['beszelagent'], $services['beszelfilter']);
        $services[self::SERVICE_NAME] = [
            'image' => 'python:3.12-alpine',
            'restart' => 'unless-stopped',
            'user' => '0:0',
            'entrypoint' => ['python', '-c'],
            'command' => [$script],
            // No SERVICE_URL_*: the monitor gets no domain and no Traefik route.
            'environment' => [
                'SUFFIX=-'.$project,
                'SELF='.self::SERVICE_NAME.'-'.$project,
                'VOLUME_PREFIX='.$project.'_',
                'RETIRE=cadvisor-'.$project.',prometheus-'.$project.',beszelagent-'.$project.',beszelfilter-'.$project,
                'RETIRE_VOLUMES='.$project.'_beszel-data,'.$project.'_beszel-run',
            ],
            'volumes' => self::filterVolumes(),
        ];
        $yaml['services'] = $services;
        if (! is_array($volumes)) {
            $volumes = [];
        }
        unset($volumes['beszel-run'], $volumes['beszel-data']);
        $volumes['monitor-data'] = ['driver' => 'local'];
        $yaml['volumes'] = $volumes;

        return Yaml::dump($yaml, 8, 2);
    }

    /**
     * @param  list<string>  $present
     */
    public static function forgetExtraApplications(Service $service, array $present): void
    {
        $extra = array_values(array_diff(['beszelagent', 'beszelfilter', 'cadvisor', 'prometheus'], $present));
        if ($extra === []) {
            return;
        }

        $service->applications()->whereIn('name', $extra)->delete();
    }

    /**
     * The Resources page at GetCloud's address, or null when the service has no monitor.
     */
    public static function urlFor(Service $service): ?string
    {
        if (! $service->supportsOdooJupyter() || self::monitorApplication($service) === null) {
            return null;
        }
        $environment = $service->environment;
        $project = $environment?->project;
        if ($environment === null || $project === null) {
            return null;
        }

        return route('project.service.resources', [
            'project_uuid' => $project->uuid,
            'environment_uuid' => $environment->uuid,
            'service_uuid' => $service->uuid,
        ]);
    }

    /**
     * Shell command that prints the monitor's JSON report for one range, read from inside its container.
     */
    public static function reportCommand(Service $service, string $range): ?string
    {
        if (! in_array($range, self::RANGES, true) || preg_match('/\A[A-Za-z0-9]+\z/', (string) $service->uuid) !== 1) {
            return null;
        }
        $python = 'import urllib.request as u;print(u.urlopen("http://127.0.0.1:8090/api/data?range='.$range.'",timeout=20).read().decode())';

        return 'docker exec '.self::SERVICE_NAME.'-'.$service->uuid.' python -c '.escapeshellarg($python);
    }

    /**
     * The monitor is private: drop any domain an older build gave it (sslip or /_recursos).
     */
    public static function detachRoute(Service $service): bool
    {
        $monitor = $service->supportsOdooJupyter() ? self::monitorApplication($service) : null;
        if ($monitor === null || blank($monitor->fqdn)) {
            return false;
        }
        $monitor->forceFill(['fqdn' => null])->save();

        return true;
    }

    /**
     * The service parser rewrites host binds other than the Docker socket.
     * Monitor is the only container that may hold that socket.
     *
     * @param  array<string, mixed>  $services
     * @return array<string, mixed>
     */
    public static function alignServices(array $services): array
    {
        if (! isset($services[self::SERVICE_NAME]) || ! is_array($services[self::SERVICE_NAME])) {
            return $services;
        }
        if (($services[self::SERVICE_NAME]['image'] ?? '') !== 'python:3.12-alpine') {
            return $services;
        }

        $kept = [];
        foreach ($services[self::SERVICE_NAME]['volumes'] ?? [] as $volume) {
            if (is_string($volume) && ! str_starts_with($volume, '/var/run/docker.sock:')) {
                $kept[] = $volume;
            }
        }
        array_unshift($kept, '/var/run/docker.sock:/var/run/docker.sock:ro');
        $services[self::SERVICE_NAME]['volumes'] = $kept;

        return $services;
    }

    /**
     * @return list<string>
     */
    public static function filterVolumes(): array
    {
        return [
            '/var/run/docker.sock:/var/run/docker.sock:ro',
            'monitor-data:/data',
        ];
    }

    public static function hidesTerminal(string $name): bool
    {
        return in_array(strtolower($name), ['beszelagent', 'beszelfilter', self::SERVICE_NAME], true);
    }

    /**
     * The container program, resources/getcloud-monitor/monitor.py, or '' when the build lacks it.
     * It may not contain a dollar sign: Compose would read it as a variable.
     */
    public static function script(): string
    {
        return self::bundledFile('monitor.py');
    }

    /**
     * The Resources page, served by GetCloud, or null when the build lacks it.
     */
    public static function page(string $title, string $dataUrl, string $backUrl): ?string
    {
        $html = self::bundledFile('index.html');
        if ($html === '') {
            return null;
        }

        return strtr($html, [
            '__TITLE__' => e($title),
            '__BACK_URL__' => e($backUrl),
            '__DATA_URL__' => (string) json_encode($dataUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
        ]);
    }

    /**
     * Reads a file from resources/getcloud-monitor without warnings (the production image must COPY it).
     */
    private static function bundledFile(string $name): string
    {
        $path = dirname(__DIR__, 2).'/resources/getcloud-monitor/'.$name;
        if (! is_file($path) || ! is_readable($path)) {
            return '';
        }

        return (string) file_get_contents($path);
    }

    private static function monitorApplication(Service $service): ?ServiceApplication
    {
        $monitor = $service->applications()->get()->firstWhere('name', self::SERVICE_NAME);

        return $monitor instanceof ServiceApplication ? $monitor : null;
    }
}
