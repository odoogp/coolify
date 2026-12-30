<?php

namespace App\Support;

use App\Domain\Odoo\OdooDomains;
use App\Models\Application;
use App\Models\OdooEnvironmentBranch;
use App\Models\OdooProfile;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use Closure;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Readable subdomains of the platform base domain for new catalog services.
 *
 * Without a wildcard domain on the server, a new WordPress got a generated sslip.io
 * address. When the base domain already points at the server, it gets
 * {project}-{app}.{base} instead. Addresses that are already saved never change.
 */
class PlatformDomain
{
    /** @var (Closure(string): list<string>)|null */
    private static ?Closure $resolver = null;

    /**
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * The host for one app of a service, or null when the server's own rules (wildcard or sslip.io) apply.
     */
    public static function hostFor(Service $service, Server $server, string $app): ?string
    {
        // Odoo takes its host from the project (see OdooGit::applyProjectHost).
        if (OdooJupyter::isOdooCompose((string) $service->docker_compose_raw)) {
            return null;
        }
        $base = self::baseFor($server);
        if ($base === null) {
            return null;
        }

        // A service that already answers elsewhere keeps that address for all of its apps.
        $answersElsewhere = $service->applications()->get()->contains(
            fn ($application): bool => $application instanceof ServiceApplication
                && filled($application->fqdn)
                && ! OdooGit::usesBaseDomain(firstDomainFromList((string) $application->fqdn))
        );
        if ($answersElsewhere) {
            return null;
        }

        $prefix = self::prefix($service, $app);
        for ($attempt = 1; $attempt <= 50; $attempt++) {
            $label = $attempt === 1 ? $prefix : $prefix.'-'.$attempt;
            if (! self::isTaken($service, $label, $base)) {
                return $label.'.'.$base;
            }
        }

        return null;
    }

    /**
     * Whether GetCloud picked this address for the app, so it may be cleared or replaced.
     */
    public static function isGenerated(Service $service, string $app, string $host): bool
    {
        $base = OdooGit::baseDomain();
        if ($base === '' || ! str_ends_with($host, '.'.$base)) {
            return false;
        }
        $label = substr($host, 0, -strlen('.'.$base));

        return preg_match('/\A'.preg_quote(self::prefix($service, $app), '/').'(-\d+)?\z/', $label) === 1;
    }

    /**
     * The base domain, only when any subdomain of it already reaches this server.
     */
    public static function baseFor(Server $server): ?string
    {
        if (filled(data_get($server, 'settings.wildcard_domain'))) {
            return null;
        }
        try {
            $base = OdooGit::baseDomain();
        } catch (Throwable) {
            return null;
        }
        if ($base === '') {
            return null;
        }
        $address = $server->public_ip ?: serverDnsTargetIp($server);
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $key = 'platform-domain:'.$base.':'.$address;
        $known = Cache::get($key);
        if (! is_bool($known)) {
            $known = in_array($address, self::addresses('gpsh-dns-check.'.$base), true);
            Cache::put($key, $known, $known ? 600 : 60);
        }

        return $known ? $base : null;
    }

    /**
     * Whether this host already leads to the server. Null when it cannot be told (no public IP, or Cloudflare in front).
     */
    public static function reaches(?Server $server, string $host): ?bool
    {
        if (! $server instanceof Server || $host === '' || (self::$resolver === null && app()->runningUnitTests())) {
            return null;
        }
        $address = $server->public_ip ?: serverDnsTargetIp($server);
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $key = 'host-reaches:'.$host.':'.$address;
        $known = Cache::get($key);
        if (is_bool($known)) {
            return $known;
        }
        $addresses = self::addresses($host);
        if (! in_array($address, $addresses, true) && collect($addresses)->contains(fn (string $ip): bool => isCloudflareIp($ip))) {
            return null;
        }
        $known = in_array($address, $addresses, true);
        Cache::put($key, $known, $known ? 600 : 30);

        return $known;
    }

    private static function prefix(Service $service, string $app): string
    {
        $project = self::slug((string) $service->environment?->project?->name, 40);
        $app = self::slug($app, 20) ?: 'app';

        return $project === '' || $project === $app ? $app : $project.'-'.$app;
    }

    private static function slug(string $value, int $length): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) str($value)->ascii())), '-');

        return trim(substr($slug, 0, $length), '-');
    }

    private static function isTaken(Service $service, string $label, string $base): bool
    {
        $host = $label.'.'.$base;

        return OdooDomains::isReserved($label)
            || $host === OdooDomains::host((string) (instanceSettings()->fqdn ?? ''))
            || OdooProfile::query()->where('subdomain', $label)->exists()
            || OdooEnvironmentBranch::query()->where('subdomain', $label)->exists()
            || ServiceApplication::query()->where('service_id', '!=', $service->id)->where('fqdn', 'like', '%://'.$host.'%')->exists()
            || Application::query()->where('fqdn', 'like', '%://'.$host.'%')->exists();
    }

    /**
     * @return list<string>
     */
    private static function addresses(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        if (app()->runningUnitTests()) {
            return [];
        }

        try {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        } catch (Throwable) {
            return [];
        }

        return collect($records)
            ->map(fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null)
            ->filter()
            ->values()
            ->all();
    }
}
