<?php

namespace App\Jobs;

use App\Models\Application;
use App\Models\LocalPersistentVolume;
use App\Models\OdooMigration;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\ServiceDatabase;
use App\Models\StandaloneClickhouse;
use App\Models\StandaloneDragonfly;
use App\Models\StandaloneKeydb;
use App\Models\StandaloneMariadb;
use App\Models\StandaloneMongodb;
use App\Models\StandaloneMysql;
use App\Models\StandalonePostgresql;
use App\Models\StandaloneRedis;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Nightly safe cleanup of what nothing uses any more:
 * - Docker volumes no container uses whose resource (by uuid in the name) is gone from GetCloud,
 *   after they have been seen orphaned for ORPHAN_GRACE_DAYS. Volumes of resources that exist, even stopped, are never touched;
 *   volumes without a GetCloud uuid in their name (anonymous, manual, Coolify's own) are skipped.
 * - GetCloud temporary files on servers (/tmp/gpsh-*, Odoo backup work-* folders) older than a day.
 * - Uploaded migration files of drafts and failed migrations untouched for ORPHAN_GRACE_DAYS, and unfinished chunk uploads older than a day.
 */
class CleanupOrphanedVolumesJob implements ShouldBeEncrypted, ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const ORPHAN_GRACE_DAYS = 7;

    public $timeout = 900;

    /** @var list<class-string> Models whose uuid names their Docker volumes. */
    private const RESOURCE_MODELS = [
        Application::class,
        Service::class,
        ServiceApplication::class,
        ServiceDatabase::class,
        StandalonePostgresql::class,
        StandaloneRedis::class,
        StandaloneMongodb::class,
        StandaloneMysql::class,
        StandaloneMariadb::class,
        StandaloneKeydb::class,
        StandaloneDragonfly::class,
        StandaloneClickhouse::class,
    ];

    public function middleware(): array
    {
        return [(new WithoutOverlapping('cleanup-orphaned-volumes'))->expireAfter(900)->dontRelease()];
    }

    public function handle(): void
    {
        $this->cleanupLocalMigrationFiles();

        $knownUuids = self::knownUuids();
        $knownVolumes = LocalPersistentVolume::query()->pluck('name')->filter()->flip()->all();

        foreach ($this->servers() as $server) {
            try {
                $this->cleanupServer($server, $knownUuids, $knownVolumes);
            } catch (\Throwable $e) {
                Log::warning("CleanupOrphanedVolumesJob - error on server {$server->name}: {$e->getMessage()}");
            }
        }
    }

    /**
     * Volumes to remove now, and the updated "first seen orphaned" map to keep for the next run.
     *
     * @param  list<string>  $danglingVolumes  volumes no container uses
     * @param  array<string, true>  $knownUuids
     * @param  array<string, int|string>  $knownVolumes  names of persistent volumes GetCloud still records
     * @param  array<string, int>  $firstSeen  volume name => unix time it was first seen orphaned
     * @return array{remove: list<string>, first_seen: array<string, int>}
     */
    public static function orphanVolumes(array $danglingVolumes, array $knownUuids, array $knownVolumes, array $firstSeen, int $now): array
    {
        $remove = [];
        $seen = [];
        foreach ($danglingVolumes as $volume) {
            if (! self::isOrphan($volume, $knownUuids, $knownVolumes)) {
                continue;
            }
            $since = $firstSeen[$volume] ?? $now;
            $seen[$volume] = $since;
            if ($now - $since >= self::ORPHAN_GRACE_DAYS * 86400) {
                $remove[] = $volume;
            }
        }

        return ['remove' => $remove, 'first_seen' => $seen];
    }

    /**
     * @param  array<string, true>  $knownUuids
     * @param  array<string, int|string>  $knownVolumes
     */
    public static function isOrphan(string $volume, array $knownUuids, array $knownVolumes): bool
    {
        if ($volume === '' || isset($knownVolumes[$volume]) || str_starts_with($volume, 'coolify')) {
            return false;
        }
        if (preg_match_all('/(?<![a-z0-9])[a-z0-9]{24}(?![a-z0-9])/', $volume, $matches) < 1) {
            return false;
        }

        foreach ($matches[0] as $uuid) {
            if (isset($knownUuids[$uuid])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Remote commands that delete GetCloud temporary files older than a day.
     *
     * @return list<string>
     */
    public static function temporaryFilesCommands(): array
    {
        return [
            "find /tmp -mindepth 1 -maxdepth 1 -name 'gpsh-*' -mmin +1440 -exec rm -rf {} +",
            'find '.escapeshellarg(backup_dir().'/odoo')." -mindepth 2 -maxdepth 2 -type d -name 'work-*' -mmin +1440 -exec rm -rf {} +",
        ];
    }

    /**
     * Every resource uuid GetCloud still has, soft-deleted rows included (their deletion may still be running).
     *
     * @return array<string, true>
     */
    public static function knownUuids(): array
    {
        $uuids = [];
        foreach (self::RESOURCE_MODELS as $model) {
            $query = $model::query()->withoutGlobalScopes();
            if (in_array(SoftDeletes::class, class_uses_recursive($model), true)) {
                $query->withTrashed();
            }
            foreach ($query->pluck('uuid') as $uuid) {
                if (is_string($uuid) && $uuid !== '') {
                    $uuids[$uuid] = true;
                }
            }
        }

        return $uuids;
    }

    /**
     * @param  array<string, true>  $knownUuids
     * @param  array<string, int|string>  $knownVolumes
     */
    private function cleanupServer(Server $server, array $knownUuids, array $knownVolumes): void
    {
        foreach (self::temporaryFilesCommands() as $command) {
            instant_remote_process([$command], $server, false);
        }

        $output = (string) instant_remote_process(['docker volume ls -q -f dangling=true'], $server, false);
        $dangling = array_values(array_filter(array_map('trim', explode("\n", $output))));

        $cacheKey = 'orphan-volumes-first-seen:'.$server->id;
        $result = self::orphanVolumes($dangling, $knownUuids, $knownVolumes, (array) Cache::get($cacheKey, []), time());

        foreach ($result['remove'] as $volume) {
            // No -f: Docker refuses a volume a container started using since the listing.
            instant_remote_process(['docker volume rm '.escapeshellarg($volume)], $server, false);
            unset($result['first_seen'][$volume]);
            Log::info("CleanupOrphanedVolumesJob - removed orphaned volume {$volume}", ['server' => $server->name]);
        }

        Cache::forever($cacheKey, $result['first_seen']);
    }

    private function cleanupLocalMigrationFiles(): void
    {
        $disk = Storage::disk('local');
        $cutoff = now()->subDays(self::ORPHAN_GRACE_DAYS);

        OdooMigration::query()
            ->with('project')
            ->whereIn('status', ['draft', 'files_ready', 'failed'])
            ->where('updated_at', '<', $cutoff)
            ->whereNotNull('database_disk_path')
            ->each(function (OdooMigration $migration) use ($disk): void {
                if ($migration->project !== null) {
                    $disk->deleteDirectory($migration->storageDirectory());
                }
                $migration->update([
                    'database_disk_path' => null,
                    'filestore_disk_path' => null,
                    'addons_disk_path' => null,
                ]);
            });

        foreach ($disk->allFiles(OdooMigration::STORAGE_ROOT.'/uploads') as $part) {
            if ($disk->lastModified($part) < now()->subDay()->getTimestamp()) {
                $disk->delete($part);
            }
        }
    }

    /**
     * @return Collection<int, Server>
     */
    private function servers(): Collection
    {
        return Server::whereRelation('settings', 'is_usable', true)
            ->whereRelation('settings', 'is_reachable', true)
            ->whereNotNull('ip')
            ->where('ip', '!=', '')
            ->whereNotIn('ip', Server::PLACEHOLDER_IPS)
            ->get()
            ->filter(fn (Server $server): bool => $server->isFunctional());
    }
}
