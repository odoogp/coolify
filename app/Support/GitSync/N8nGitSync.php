<?php

namespace App\Support\GitSync;

use App\Models\Service;
use RuntimeException;

/**
 * Workflows as JSON in GitHub. Credentials stay in each n8n (never exported), so staging
 * and production keep their own tokens.
 */
class N8nGitSync implements GitSyncAdapter
{
    public const INBOX = '/tmp/getcloud-workflows';

    public function key(): string
    {
        return 'n8n';
    }

    public function label(): string
    {
        return 'n8n';
    }

    public function repositoryLayout(): string
    {
        return (string) __('Put one exported workflow per JSON file in workflows/ (or at the root). Export with n8n export:workflow --backup so each file keeps its id; files with the same id update the existing workflow. Workflows marked active are activated. Credentials are never synced.');
    }

    public function applyCommands(Service $service, string $checkoutVolume): array
    {
        $container = self::container($service);
        $inbox = self::INBOX;
        $pack = 'set -e; src=/repo/workflows; if [ ! -d "$src" ]; then src=/repo; fi; cd "$src"; '
            .'set -- *.json; if [ ! -e "$1" ]; then echo "No workflow JSON files in workflows/ or the repository root." >&2; exit 3; fi; '
            .'tar -cf - "$@"';
        $unpack = "set -e; rm -rf {$inbox}; mkdir -p {$inbox}; tar -xf - -C {$inbox}";
        $import = 'set -e; '
            ."n8n import:workflow --separate --input={$inbox}; "
            ."for f in {$inbox}/*.json; do "
            .'id=$(node -e "const w=require(process.argv[1]);if(w&&w.active&&w.id)process.stdout.write(String(w.id))" "$f"); '
            .'if [ -n "$id" ]; then n8n update:workflow --id="$id" --active=true; fi; '
            .'done; '
            ."rm -rf {$inbox}";

        return [
            'docker run --rm --entrypoint sh -v '.escapeshellarg($checkoutVolume).':/repo:ro alpine -c '.escapeshellarg($pack)
                .' | docker exec -i '.escapeshellarg($container).' sh -c '.escapeshellarg($unpack),
            'docker exec '.escapeshellarg($container).' sh -c '.escapeshellarg($import),
        ];
    }

    public function applicationsToRestart(Service $service): array
    {
        // n8n only picks up activation changes made from the CLI after a restart of the main process.
        return [self::mainApplicationName($service)];
    }

    public static function container(Service $service): string
    {
        $name = self::mainApplicationName($service).'-'.$service->uuid;
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $name) !== 1) {
            throw new RuntimeException('The n8n container has an unexpected name.');
        }

        return $name;
    }

    private static function mainApplicationName(Service $service): string
    {
        $service->loadMissing('applications');
        $application = $service->applications->first(fn ($application): bool => (string) $application->name === 'n8n')
            ?? $service->applications->first(fn ($application): bool => str_starts_with((string) $application->name, 'n8n')
                && ! str_contains((string) $application->name, 'worker')
                && ! str_contains((string) $application->name, 'runner'));

        return (string) ($application?->name ?: 'n8n');
    }
}
