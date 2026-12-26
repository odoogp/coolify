<?php

namespace App\Support;

use App\Models\Application;
use App\Models\InstanceSettings;
use App\Models\ServiceApplication;
use RuntimeException;

/**
 * Two teams never share an address. On a shared server the proxy would send the visitors of one
 * to the other, and an address of GetCloud itself would let somebody imitate the login.
 * The usual "already in use" warning only knows the person's own team and can be skipped; this cannot.
 */
class DomainGuard
{
    public static function ensureFree(ServiceApplication|Application $resource): void
    {
        $hosts = self::hosts($resource instanceof Application
            ? $resource->fqdn.','.self::composeDomains($resource->docker_compose_domains)
            : $resource->fqdn);
        if ($hosts === []) {
            return;
        }

        $teamId = $resource instanceof Application
            ? $resource->environment?->project?->team_id
            : $resource->service?->environment?->project?->team_id;
        if ($teamId === null) {
            return;
        }

        if ((int) $teamId !== 0) {
            $settings = InstanceSettings::query()->find(0);
            $reserved = self::hosts($settings?->fqdn.','.$settings?->public_website_url);
            self::refuse(array_intersect($hosts, $reserved));
        }

        $serverId = $resource instanceof Application
            ? $resource->destination?->server_id
            : $resource->service?->server_id;
        if ($serverId === null) {
            return;
        }

        foreach ($hosts as $host) {
            $like = '%'.addcslashes($host, '%_\\').'%';
            $services = ServiceApplication::query()
                ->where('fqdn', 'like', $like)
                ->whereHas('service', fn ($query) => $query->where('server_id', $serverId)
                    ->whereHas('environment.project', fn ($project) => $project->where('team_id', '!=', $teamId)))
                ->pluck('fqdn');
            $applications = Application::query()
                ->where(fn ($query) => $query->where('fqdn', 'like', $like)->orWhere('docker_compose_domains', 'like', $like))
                ->whereHas('environment.project', fn ($project) => $project->where('team_id', '!=', $teamId))
                ->get()
                ->filter(fn (Application $application): bool => (int) $application->destination?->server_id === (int) $serverId)
                ->map(fn (Application $application): string => $application->fqdn.','.self::composeDomains($application->docker_compose_domains));

            foreach ($services->merge($applications) as $taken) {
                self::refuse(array_intersect([$host], self::hosts($taken)));
            }
        }
    }

    /**
     * @param  array<int, string>  $hosts
     */
    private static function refuse(array $hosts): void
    {
        if ($hosts !== []) {
            // Never says who has it: that is information about another client.
            throw new RuntimeException(__('The address :host is not available. Choose another one.', ['host' => reset($hosts)]));
        }
    }

    private static function composeDomains(?string $json): string
    {
        return collect(json_decode((string) $json, true) ?: [])
            ->map(fn (mixed $row): string => (string) data_get($row, 'domain'))
            ->implode(',');
    }

    /**
     * @return list<string>
     */
    private static function hosts(?string $domains): array
    {
        return collect(explode(',', (string) $domains))
            ->map(fn (string $domain): string => strtolower(trim($domain)))
            ->map(fn (string $domain): string => rtrim((string) (parse_url(str_contains($domain, '://') ? $domain : 'https://'.$domain, PHP_URL_HOST) ?: ''), '.'))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }
}
