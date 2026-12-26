<?php

namespace App\Support\GitSync;

use App\Models\LocalPersistentVolume;
use App\Models\Service;
use RuntimeException;

/**
 * A static website: the pages of the repository, served as they are.
 */
class WebsiteGitSync implements GitSyncAdapter
{
    /** Where the pages may live, in order. The first one with an index.html wins. */
    public const SOURCES = ['.', 'public', 'dist', 'build', 'site', 'docs'];

    public function key(): string
    {
        return 'website';
    }

    public function label(): string
    {
        return 'Website';
    }

    public function repositoryLayout(): string
    {
        return (string) __('Put index.html and the rest of your pages, images and videos at the root of the repository (or inside public/ or dist/). Each push replaces the whole site.');
    }

    public function applyCommands(Service $service, string $checkoutVolume): array
    {
        $sources = implode(' ', self::SOURCES);
        // The new copy is prepared next to the live one and swapped at the end, so a failed
        // sync leaves the previous site online. Hidden files (.git, .env) are never published.
        $script = 'set -e; src=""; '
            ."for dir in {$sources}; do if [ -f \"/repo/\$dir/index.html\" ]; then src=\"/repo/\$dir\"; break; fi; done; "
            .'if [ -z "$src" ]; then echo "No index.html at the root of the repository, public/ or dist/." >&2; exit 3; fi; '
            .'rm -rf /site/next /site/previous; mkdir -p /site/next; '
            .'cp -R "$src"/. /site/next/; '
            .'find /site/next -mindepth 1 -name ".*" ! -name .well-known -prune -exec rm -rf {} +; '
            .'find /site/next -type l -exec rm -f {} +; '
            .'chmod -R a+rX /site/next; '
            .'if [ -d /site/current ]; then mv /site/current /site/previous; fi; '
            .'mv /site/next /site/current; rm -rf /site/previous; '
            .'echo "Website updated"';

        return [
            'docker run --rm --entrypoint sh -v '.escapeshellarg($checkoutVolume).':/repo:ro -v '
                .escapeshellarg(self::siteVolume($service)).':/site alpine -c '.escapeshellarg($script),
        ];
    }

    public function applicationsToRestart(Service $service): array
    {
        // nginx reads the new files on the next request.
        return [];
    }

    public static function siteVolume(Service $service): string
    {
        $service->loadMissing('applications.persistentStorages');
        $storage = $service->applications
            ->firstWhere('name', 'website')
            ?->persistentStorages
            ->first(fn (LocalPersistentVolume $volume): bool => rtrim((string) $volume->mount_path, '/') === '/srv/website');
        $name = (string) ($storage?->name ?: $service->uuid.'_website-files');
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $name) !== 1) {
            throw new RuntimeException('The website files volume has an unexpected name.');
        }

        return $name;
    }
}
