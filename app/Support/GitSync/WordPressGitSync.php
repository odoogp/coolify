<?php

namespace App\Support\GitSync;

use App\Models\LocalPersistentVolume;
use App\Models\Service;
use RuntimeException;

/**
 * Own themes, plugins and mu-plugins from GitHub. WordPress core, uploads, third-party
 * plugins installed from the dashboard and the database never come from the repository.
 */
class WordPressGitSync implements GitSyncAdapter
{
    /** Folders of wp-content the repository may own. */
    public const MANAGED_FOLDERS = ['themes', 'plugins', 'mu-plugins'];

    public function key(): string
    {
        return 'wordpress';
    }

    public function label(): string
    {
        return 'WordPress';
    }

    public function repositoryLayout(): string
    {
        return (string) __('Put your own code in themes/, plugins/ or mu-plugins/ (at the root or inside wp-content/). Each folder in the repository replaces the one with the same name; plugins installed from the dashboard stay untouched. Uploads and the database are never synced.');
    }

    public function applyCommands(Service $service, string $checkoutVolume): array
    {
        $siteVolume = self::siteVolume($service);
        $folders = implode(' ', self::MANAGED_FOLDERS);
        // Item by item: only what the repository contains is replaced.
        $script = 'set -e; src=/repo; if [ -d /repo/wp-content ]; then src=/repo/wp-content; fi; '
            ."for kind in {$folders}; do "
            .'if [ ! -d "$src/$kind" ]; then continue; fi; '
            .'mkdir -p "/site/wp-content/$kind"; '
            .'for item in "$src/$kind"/* "$src/$kind"/.[!.]*; do '
            .'if [ ! -e "$item" ]; then continue; fi; '
            .'name="${item##*/}"; '
            .'if [ "$name" = ".git" ]; then continue; fi; '
            .'rm -rf "/site/wp-content/$kind/$name"; '
            .'cp -a "$item" "/site/wp-content/$kind/$name"; '
            .'echo "Synced $kind/$name"; '
            .'done; '
            .'done; '
            .'chown -R 33:33 /site/wp-content || true';

        return [
            'docker run --rm --entrypoint sh -v '.escapeshellarg($checkoutVolume).':/repo:ro -v '
                .escapeshellarg($siteVolume).':/site alpine -c '.escapeshellarg($script),
        ];
    }

    public function applicationsToRestart(Service $service): array
    {
        // PHP reads the new files on the next request.
        return [];
    }

    public static function siteVolume(Service $service): string
    {
        $service->loadMissing('applications.persistentStorages');
        $application = $service->applications->first(fn ($application): bool => str_starts_with((string) $application->name, 'wordpress'));
        $storage = $application?->persistentStorages->first(
            fn (LocalPersistentVolume $volume): bool => rtrim((string) $volume->mount_path, '/') === '/var/www/html'
        );
        $name = (string) ($storage?->name ?: $service->uuid.'_wordpress-files');
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $name) !== 1) {
            throw new RuntimeException('The WordPress files volume has an unexpected name.');
        }

        return $name;
    }
}
