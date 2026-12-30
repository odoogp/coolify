<?php

namespace App\Support;

use App\Domain\Odoo\OdooDomains;
use App\Enums\ProxyTypes;
use App\Jobs\SyncDomainBridgeJob;
use App\Models\Application;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Serves an Odoo address of the platform base domain when Odoo lives on another server.
 *
 * Every *.{base} address leads to the main server, whose proxy only knows its own containers, so
 * an Odoo on another server never got its certificate. A small container on the main server takes
 * the address (the proxy there issues the certificate) and forwards the visits to the right server.
 */
class DomainBridge
{
    private const IMAGE = 'caddy:2.10-alpine';

    private const NETWORK = 'getcloud-bridge';

    /**
     * The address of this service that has to go through the main server, or null when it does not need to.
     */
    public static function hostFor(Service $service): ?string
    {
        $server = $service->server;
        if (! $server instanceof Server || (int) $server->id === 0 || ! OdooJupyter::isOdooCompose((string) $service->docker_compose_raw)) {
            return null;
        }

        $host = strtolower((string) parse_url(OdooGit::publicHttpsUrl($service), PHP_URL_HOST));
        $base = OdooGit::baseDomain();
        if ($base === '' || preg_match('/\A[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.'.preg_quote($base, '/').'\z/', $host) !== 1) {
            return null;
        }

        return self::ownsHost($service, $host, $base)
            && self::targetAddress($server) !== null
            && self::leadsToMainServer($server, $host) ? $host : null;
    }

    /**
     * Whether visits to this host reach the server through the main one, so no DNS record is missing.
     */
    public static function covers(?Server $server, string $host): bool
    {
        if (! $server instanceof Server || $host === '' || (int) $server->id === 0) {
            return false;
        }

        return ServiceApplication::query()
            ->whereIn('fqdn', ['https://'.$host, 'http://'.$host])
            ->whereRelation('service', 'server_id', $server->id)
            ->with('service')
            ->get()
            ->contains(fn (ServiceApplication $application): bool => $application->service instanceof Service
                && self::hostFor($application->service) === strtolower($host));
    }

    /**
     * Creates, updates or removes the bridge of this service. Returns whether it has one.
     */
    public static function sync(Service $service): bool
    {
        $main = self::mainServer();
        $name = self::containerName($service);
        if ($main === null || $name === null) {
            return false;
        }

        $host = self::hostFor($service);
        $current = trim((string) instant_remote_process([
            'docker inspect --format '.escapeshellarg('{{index .Config.Labels "getcloud.bridge"}}|{{.State.Running}}').' '.$name.' 2>/dev/null || true',
        ], $main, false));

        if ($host === null) {
            // Only when the address certainly moved to its own server: a failed DNS lookup must not cut a live site.
            if ($current !== '' && self::noLongerNeeded($service)) {
                self::remove($service);
            }

            return false;
        }

        $address = (string) self::targetAddress($service->server);
        $fingerprint = substr(hash('sha256', implode('|', [self::IMAGE, $host, $address, (string) $main->traefikTlsCertResolver($host)])), 0, 16);
        if ($current === $fingerprint.'|true') {
            instant_remote_process([coolifyProxyNetworkConnectCommand(self::NETWORK, $main)], $main, false);

            return true;
        }
        // Another site (one added by hand in the main proxy, for example) already answers there: leave it alone.
        if ($current === '' && app(PublicHttps::class)->status($host) !== PublicHttps::PENDING) {
            return false;
        }

        instant_remote_process(self::startCommands($name, $host, $address, $fingerprint, $main), $main);

        return true;
    }

    public static function remove(Service $service): void
    {
        $main = self::mainServer();
        $name = self::containerName($service);
        if ($main === null || $name === null || (int) $service->server_id === 0) {
            return;
        }

        try {
            instant_remote_process(["docker rm -f {$name} >/dev/null 2>&1 || true"], $main, false);
        } catch (Throwable $exception) {
            Log::warning('The address bridge of a service could not be removed.', [
                'service_id' => $service->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return list<string>
     */
    public static function startCommands(string $name, string $host, string $address, string $fingerprint, Server $main): array
    {
        $upstream = 'https://'.(str_contains($address, ':') ? '['.$address.']' : $address);
        $router = "traefik.http.routers.{$name}";
        $labels = [
            'coolify.managed=true',
            "getcloud.bridge={$fingerprint}",
            'traefik.enable=true',
            'traefik.docker.network='.self::NETWORK,
            "{$router}.rule=Host(`{$host}`)",
            "{$router}.entrypoints=https",
            "{$router}.tls=true",
            "{$router}.service={$name}",
            "traefik.http.services.{$name}.loadbalancer.server.port=80",
        ];
        $resolver = $main->traefikTlsCertResolver($host);
        if ($resolver !== null) {
            $labels[] = "{$router}.tls.certresolver={$resolver}";
        }

        return [
            'docker network inspect '.self::NETWORK.' >/dev/null 2>&1 || docker network create --attachable '.self::NETWORK,
            'docker image inspect '.self::IMAGE.' >/dev/null 2>&1 || docker pull '.self::IMAGE,
            "docker rm -f {$name} >/dev/null 2>&1 || true",
            "docker run -d --name {$name} --restart unless-stopped --network ".self::NETWORK
                .' --memory 256m --cap-drop ALL --cap-add NET_BIND_SERVICE '
                .implode(' ', array_map(fn (string $label): string => '--label '.escapeshellarg($label), $labels))
                // The other server only has a temporary certificate for this name, so the hop is encrypted but not verified.
                .' '.self::IMAGE.' caddy reverse-proxy --from :80 --to '.escapeshellarg($upstream).' --insecure',
            coolifyProxyNetworkConnectCommand(self::NETWORK, $main),
        ];
    }

    private static function containerName(Service $service): ?string
    {
        return preg_match('/\A[A-Za-z0-9]+\z/', (string) $service->uuid) === 1 ? 'getcloud-bridge-'.$service->uuid : null;
    }

    private static function mainServer(): ?Server
    {
        $main = Server::query()->find(0);

        return $main instanceof Server
            && $main->isFunctional()
            && ($main->usesExternalProxyNetworkConnect() || $main->proxyType() === ProxyTypes::TRAEFIK->value)
                ? $main
                : null;
    }

    /**
     * Only the address GetCloud gave this environment. Otherwise a client could type the address of
     * the panel or of another client and receive its visits.
     */
    private static function ownsHost(Service $service, string $host, string $base): bool
    {
        $environment = $service->environment;
        $project = $environment?->project;
        if ($project === null || OdooGit::hostFor($project, $environment) !== $host) {
            return false;
        }

        return ! OdooDomains::isReserved(substr($host, 0, -strlen('.'.$base)))
            && $host !== OdooDomains::host((string) (instanceSettings()->fqdn ?? ''))
            && ! ServiceApplication::query()->where('service_id', '!=', $service->id)->where('fqdn', 'like', '%://'.$host.'%')->exists()
            && ! Application::query()->where('fqdn', 'like', '%://'.$host.'%')->exists();
    }

    /**
     * The public address of the server. A private one would open the main server's own network to the internet.
     */
    private static function targetAddress(Server $server): ?string
    {
        $address = $server->public_ip ?: serverDnsTargetIp($server);

        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false ? $address : null;
    }

    private static function leadsToMainServer(Server $server, string $host): bool
    {
        $main = self::mainServer();

        return $main !== null
            && self::targetAddress($server) !== ($main->public_ip ?: serverDnsTargetIp($main))
            && PlatformDomain::reaches($main, $host) === true
            && PlatformDomain::reaches($server, $host) === false;
    }

    private static function noLongerNeeded(Service $service): bool
    {
        $host = (string) parse_url(OdooGit::publicHttpsUrl($service), PHP_URL_HOST);

        return $host !== '' && PlatformDomain::reaches($service->server, $host) === true;
    }

    /**
     * Repairs a missing bridge while someone waits for the site, at most once a minute.
     */
    public static function requestSync(Service $service): void
    {
        if (Cache::add('domain-bridge-sync:'.$service->id, true, 60) && self::hostFor($service) !== null) {
            SyncDomainBridgeJob::dispatch((int) $service->id);
        }
    }
}
