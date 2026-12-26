<?php

namespace App\Domain\Odoo;

use App\Models\Environment;
use App\Models\OdooEnvironmentBranch;
use App\Models\OdooProfile;
use App\Models\Project;

class OdooDomains
{
    /** Labels that belong to the platform, never to a client's Odoo. */
    private const RESERVED_LABELS = ['www', 'app', 'api', 'admin', 'panel', 'mail', 'smtp', 'mcp', 'status', 'docs', 'support', 'billing', 'login', 'auth'];

    /**
     * Subdomain an Odoo project gets when it is launched without one: its name as a DNS label,
     * numbered when another project already uses it. Without it the instance fell back to a
     * generated sslip.io address, which is not the client's domain and often has no certificate.
     */
    public static function defaultSubdomain(Project $project): ?string
    {
        $base = self::normalizedBaseDomain((string) (instanceSettings()->odoo_base_domain ?? ''));
        if ($base === '') {
            return null;
        }

        $label = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) str($project->name)->ascii())), '-');
        $label = trim(substr($label !== '' ? $label : 'odoo', 0, 50), '-');
        $panelHost = self::host((string) (instanceSettings()->fqdn ?? ''));

        for ($attempt = 1; $attempt <= 200; $attempt++) {
            $candidate = $attempt === 1 ? $label : $label.'-'.$attempt;
            $taken = in_array($candidate, self::RESERVED_LABELS, true)
                || $candidate.'.'.$base === $panelHost
                || OdooProfile::query()->where('subdomain', $candidate)->where('project_id', '!=', $project->id)->exists()
                || OdooEnvironmentBranch::query()->where('subdomain', $candidate)->exists();
            if (! $taken) {
                return $candidate;
            }
        }

        return null;
    }

    public static function isReserved(string $label): bool
    {
        return in_array($label, self::RESERVED_LABELS, true);
    }

    public static function normalizedBaseDomain(string $domain): string
    {
        $base = strtolower(trim($domain));
        $base = preg_replace('#^https?://#', '', $base) ?? '';
        $base = explode('/', $base)[0];
        $base = explode(':', $base)[0];

        return preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $base) === 1
            ? $base
            : '';
    }

    public static function projectHost(string $subdomain, string $baseDomain, ?string $environment = null, int $environmentId = 0, ?bool $isProduction = null): string
    {
        $base = self::normalizedBaseDomain($baseDomain);
        $label = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($subdomain)), '-');
        if ($base === '' || $label === '') {
            return '';
        }
        $suffix = '';
        $treatAsProduction = $isProduction ?? ($environment === null || strcasecmp((string) $environment, 'production') === 0);
        if (! $treatAsProduction) {
            $branch = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $environment)), '-');
            $suffix = '-'.($branch !== '' ? $branch : 'staging').'-'.$environmentId;
        }
        $label = trim(substr($label, 0, max(1, 63 - strlen($suffix))), '-').$suffix;
        $label = trim(substr($label, 0, 63), '-');

        return $label === '' ? '' : $label.'.'.$base;
    }

    /**
     * Subdomain of an extra production environment that has none of its own: its name,
     * with its id when another project or environment already holds that label.
     */
    public static function environmentLabel(Environment $environment): string
    {
        $label = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower((string) str($environment->name)->ascii())), '-');
        $label = trim(substr($label !== '' ? $label : 'odoo', 0, 50), '-');
        $taken = in_array($label, self::RESERVED_LABELS, true)
            || OdooProfile::query()->where('subdomain', $label)->exists()
            || OdooEnvironmentBranch::query()->where('subdomain', $label)->where('environment_id', '!=', $environment->id)->exists();

        return $taken ? $label.'-'.$environment->id : $label;
    }

    public static function host(string $domain): string
    {
        $domain = trim($domain);
        if (! str_contains($domain, '://')) {
            $domain = 'https://'.$domain;
        }

        $host = parse_url($domain, PHP_URL_HOST);

        return strtolower(rtrim((string) $host, '.'));
    }

    public static function collides(Project $project, string $domain, ?int $exceptEnvironmentId = null): bool
    {
        $host = self::host($domain);
        if ($host === '') {
            return true;
        }

        $environmentIds = $project->environments()->pluck('id');

        $used = OdooEnvironmentBranch::query()
            ->whereIn('environment_id', $environmentIds)
            ->when($exceptEnvironmentId !== null, fn ($query) => $query->where('environment_id', '!=', $exceptEnvironmentId))
            ->whereNotNull('domain')
            ->pluck('domain');

        foreach ($used as $existing) {
            if (self::host((string) $existing) === $host) {
                return true;
            }
        }

        return false;
    }
}
