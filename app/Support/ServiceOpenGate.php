<?php

namespace App\Support;

use App\Models\Service;
use App\Models\ServiceApplication;

/**
 * Sends "Open" links through GetCloud, which waits for the certificate before leaving the panel.
 */
class ServiceOpenGate
{
    /**
     * The panel link that opens this address, or the address itself when it is not one of the service's own.
     */
    public static function href(Service $service, string $url): string
    {
        $project = $service->environment?->project;
        if ($project === null || self::target($service, $url) === null) {
            return $url;
        }

        return route('project.service.open', array_filter([
            'project_uuid' => $project->uuid,
            'environment_uuid' => $service->environment->uuid,
            'service_uuid' => $service->uuid,
            'to' => $url === OdooGit::publicHttpsUrl($service) ? null : $url,
        ]));
    }

    /**
     * The address to open. Only hosts saved on the service are accepted, so this is never an open redirect.
     */
    public static function target(Service $service, ?string $url = null): ?string
    {
        if (blank($url)) {
            return OdooGit::publicHttpsUrl($service) ?: null;
        }
        if (preg_match('#\Ahttps://[^\s\\\\@]+\z#i', $url) !== 1) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $hosts = $service->applications()->get()
            ->filter(fn ($application): bool => $application instanceof ServiceApplication)
            ->flatMap(fn (ServiceApplication $application): array => explode(',', (string) $application->fqdn))
            ->map(fn (string $fqdn): string => strtolower((string) parse_url(OdooGit::httpsUrl($fqdn), PHP_URL_HOST)))
            ->filter();

        return $host !== '' && $hosts->contains($host) ? $url : null;
    }

    public static function isWaiting(string $url): bool
    {
        if (isDev()) {
            return false;
        }

        return app(PublicHttps::class)->status((string) parse_url($url, PHP_URL_HOST)) === PublicHttps::PENDING;
    }

    /**
     * Whether visitors have to wait: the data is still being copied, or the certificate is not there yet.
     */
    public static function mustWait(Service $service, string $url): bool
    {
        $waiting = self::isWaiting($url);
        if ($waiting) {
            DomainBridge::requestSync($service);
        }

        return $waiting || OdooGit::isCopyingData($service);
    }

    /**
     * The branded waiting page. It asks GetCloud every few seconds and reloads when the site is ready.
     */
    public static function waitingPage(Service $service, string $url): string
    {
        $copying = OdooGit::isCopyingData($service);
        // Without the DNS record the certificate never arrives, so waiting alone does not help.
        $host = (string) parse_url($url, PHP_URL_HOST);
        $lost = ! $copying && PlatformDomain::reaches($service->server, $host) === false && DomainBridge::hostFor($service) !== $host;

        return OdooJupyter::waitingPageMarkup(
            message: (string) match (true) {
                $copying => __('We are copying the database and files.'),
                $lost => __('The address of your site does not point to its server yet.'),
                default => __('We are preparing the secure address of your site.'),
            },
            sub: (string) match (true) {
                $copying => __('A large database can take several minutes. This page opens Odoo on its own when the copy ends.'),
                $lost => __('Add the DNS record shown in Domains. This page opens your site on its own when it is ready.'),
                default => __('It usually takes less than a minute. This page opens it on its own.'),
            },
            readySub: (string) __('Opening your site…'),
            pollUrl: route('project.service.open.status', array_filter([
                'project_uuid' => $service->environment->project->uuid,
                'environment_uuid' => $service->environment->uuid,
                'service_uuid' => $service->uuid,
                'to' => $url === OdooGit::publicHttpsUrl($service) ? null : $url,
            ])),
            skipUrl: $lost || $copying ? null : $url,
        );
    }
}
