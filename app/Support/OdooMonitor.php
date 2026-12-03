<?php

namespace App\Support;

use App\Models\Service;
use App\Models\ServiceApplication;
use Symfony\Component\Yaml\Yaml;

/**
 * GetCloud Resources for one Odoo branch: a small container that samples CPU, memory and
 * volume sizes of that stack only, keeps the history, and serves the dashboard under the
 * Odoo domain at /_recursos (Traefik's longer PathPrefix rule wins over Odoo's Host rule),
 * so the server's IP never shows in the address.
 */
class OdooMonitor
{
    public const SERVICE_NAME = 'monitor';

    public const PATH = '/_recursos';

    public const PORT = '8090';

    private const LINK_SECONDS = 120;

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
        $command = (string) data_get($services, self::SERVICE_NAME.'.command.0', '');
        $volumes = $yaml['volumes'] ?? [];
        // A changed monitor.py or index.html rewrites the command, so updates roll out on the next start.
        if (
            $command === self::script()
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
            'command' => [self::script()],
            'environment' => [
                'SERVICE_URL_MONITOR_'.self::PORT,
                'TOKEN=${SERVICE_PASSWORD_MONITOR}',
                'BASE_PATH='.self::PATH,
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
     * GetCloud link that opens the Resources dashboard (it signs a fresh ticket on click).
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
     * Direct dashboard address with a ticket valid for two minutes, or null when it cannot open.
     */
    public static function openUrl(Service $service, ?int $now = null): ?string
    {
        if (! $service->supportsOdooJupyter() || self::monitorApplication($service) === null) {
            return null;
        }
        $base = self::dashboardBase($service);
        $secret = (string) ($service->environment_variables()->where('key', 'SERVICE_PASSWORD_MONITOR')->first()?->value ?? '');
        if ($base === null || $secret === '') {
            return null;
        }

        return $base.'/?t='.self::ticket($secret, ($now ?? time()) + self::LINK_SECONDS);
    }

    public static function ticket(string $secret, int $expires): string
    {
        $payload = 'open.'.$expires;

        return $payload.'.'.hash_hmac('sha256', $payload, $secret);
    }

    /**
     * Odoo's public address plus /_recursos, or null without a plain https host.
     */
    public static function dashboardBase(Service $service): ?string
    {
        $odoo = rtrim(OdooGit::publicHttpsUrl($service), '/');
        if (preg_match('#\Ahttps://[A-Za-z0-9.-]+\z#', $odoo) !== 1) {
            return null;
        }

        return $odoo.self::PATH;
    }

    /**
     * Point the monitor at Odoo's domain under /_recursos, listening on its container port.
     */
    public static function alignRoute(Service $service): bool
    {
        if (! $service->supportsOdooJupyter()) {
            return false;
        }
        $monitor = self::monitorApplication($service);
        $base = self::dashboardBase($service);
        if ($monitor === null || $base === null) {
            return false;
        }

        $wanted = [
            'fqdn' => $base,
            'ports' => self::PORT,
            'is_force_https_enabled' => true,
            'is_stripprefix_enabled' => true,
            'is_gzip_enabled' => false,
        ];
        // Loose comparison: the flags without casts come back from the database as 0/1 or "t"/"f".
        $changes = array_filter(
            $wanted,
            fn (mixed $value, string $key): bool => is_bool($value)
                ? (bool) filter_var($monitor->getAttribute($key), FILTER_VALIDATE_BOOLEAN) !== $value
                : (string) $monitor->getAttribute($key) !== (string) $value,
            ARRAY_FILTER_USE_BOTH,
        );
        if ($changes === []) {
            return false;
        }
        $monitor->forceFill($changes)->save();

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
     * The container program: resources/getcloud-monitor/monitor.py with the dashboard inlined.
     * Neither file may contain a dollar sign: Compose would read it as a variable.
     */
    public static function script(): string
    {
        static $script = null;
        if ($script === null) {
            $html = (string) file_get_contents(dirname(__DIR__, 2).'/resources/getcloud-monitor/index.html');
            $python = (string) file_get_contents(dirname(__DIR__, 2).'/resources/getcloud-monitor/monitor.py');
            $script = str_replace(
                '__INDEX_HTML__',
                (string) json_encode($html, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $python,
            );
        }

        return $script;
    }

    private static function monitorApplication(Service $service): ?ServiceApplication
    {
        $monitor = $service->applications()->get()->firstWhere('name', self::SERVICE_NAME);

        return $monitor instanceof ServiceApplication ? $monitor : null;
    }
}
