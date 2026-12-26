<?php

namespace App\Support\GitSync;

use App\Models\Service;

/**
 * Which GitHub interaction fits each catalog service.
 *
 * - Code or config that belongs in Git gets an adapter (WordPress themes/plugins, n8n workflows, website pages).
 *   Odoo keeps its own branch-per-environment flow but shares GitCheckout, GitCommit and GithubCommitStatus.
 * - Services whose state is data or secrets get a reason instead, so the UI explains it.
 */
class GitSyncAdapters
{
    /**
     * @var array<string, class-string<GitSyncAdapter>> service_type prefix => adapter
     */
    private const ADAPTERS = [
        'wordpress' => WordPressGitSync::class,
        'n8n' => N8nGitSync::class,
        'website' => WebsiteGitSync::class,
    ];

    /**
     * @var array<string, string> service_type prefix => why GitHub does not apply
     */
    private const WITHOUT_GIT = [
        'evolution-api' => 'Evolution API keeps WhatsApp sessions and settings, not code. Connect it to n8n or Chatwoot instead of GitHub.',
        'chatwoot' => 'Chatwoot is configured from its own dashboard (inboxes, teams, automations). There is no code to keep in GitHub.',
        'uptime-kuma' => 'Uptime Kuma stores monitors, not code. GetCloud can add monitors for your domains instead.',
        'metabase' => 'Metabase keeps questions and dashboards in its database. Use its own export to move them between environments.',
        'nextcloud' => 'Nextcloud holds your files and accounts. Keep them in backups, not in GitHub.',
        'vaultwarden' => 'Vaultwarden holds passwords. Secrets must never be stored in a Git repository.',
        'umami' => 'Umami only stores analytics. Add its tracking script to your website instead of linking GitHub.',
    ];

    public static function for(Service $service): ?GitSyncAdapter
    {
        $prefix = self::matchingPrefix((string) $service->service_type, array_keys(self::ADAPTERS));

        return $prefix === null ? null : app(self::ADAPTERS[$prefix]);
    }

    public static function reasonWithoutGit(Service $service): ?string
    {
        if (self::for($service) !== null) {
            return null;
        }
        $prefix = self::matchingPrefix((string) $service->service_type, array_keys(self::WITHOUT_GIT));

        return $prefix === null ? null : (string) __(self::WITHOUT_GIT[$prefix]);
    }

    /**
     * @param  list<string>  $prefixes
     */
    private static function matchingPrefix(string $serviceType, array $prefixes): ?string
    {
        $serviceType = strtolower(trim($serviceType));
        if ($serviceType === '') {
            return null;
        }
        foreach ($prefixes as $prefix) {
            if ($serviceType === $prefix || str_starts_with($serviceType, $prefix.'-')) {
                return $prefix;
            }
        }

        return null;
    }
}
