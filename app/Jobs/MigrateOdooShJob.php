<?php

namespace App\Jobs;

use App\Actions\CoolifyTask\RunRemoteProcess;
use App\Actions\Service\StartService;
use App\Domain\Odoo\OdooVersion;
use App\Enums\ProcessStatus;
use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\OdooAuditLog;
use App\Models\OdooBackup;
use App\Models\OdooComposeTemplate;
use App\Models\OdooMigration;
use App\Models\Project;
use App\Models\Service;
use App\Support\EnsureOdooBackupSchedules;
use App\Support\OdooAddons;
use App\Support\OdooGit;
use App\Support\OdooZipBackup;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Throwable;

class MigrateOdooShJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $migrationId)
    {
        $this->onQueue('high');
    }

    public function handle(): void
    {
        $migration = OdooMigration::query()->with('project.environments.services', 'project.team.getodooPlan', 'project.odooProfile')->findOrFail($this->migrationId);
        $migration->update(['status' => 'running', 'error' => null]);
        $step = 'prepare';
        $stopped = false;

        try {
            if (! $migration->hasFiles()) {
                throw new RuntimeException(__('Upload the Odoo backup zip first.'));
            }

            $target = $migration->environment_id
                ? $migration->project->environments->firstWhere('id', $migration->environment_id)
                : $migration->project->productionEnvironment();
            if ($target === null) {
                throw new RuntimeException(__('Choose an environment before migrating.'));
            }

            $migration->markStep('prepare', 'running', __('Preparing Odoo on :environment.', ['environment' => $target->name]));
            $hadOdoo = $target->services->contains(fn ($row): bool => $row->supportsOdooJupyter());
            $service = $this->ensureOdooService($target, $migration->project);
            $service->loadMissing('destination.server');

            $isZip = $migration->isOdooZip();
            $databasePath = Storage::disk('local')->path((string) $migration->database_disk_path);
            $filestorePath = $isZip ? null : Storage::disk('local')->path((string) $migration->filestore_disk_path);
            $addonsPath = $migration->hasAddonsZip()
                ? Storage::disk('local')->path((string) $migration->addons_disk_path)
                : null;
            if (! is_file($databasePath) || ($filestorePath !== null && ! is_file($filestorePath))) {
                throw new RuntimeException(__('The uploaded backup is no longer on the server (Coolify was restarted or updated). Upload it again.'));
            }
            if ($addonsPath !== null && ! is_file($addonsPath)) {
                throw new RuntimeException(__('The modules zip is missing on disk.'));
            }

            $server = $service->destination?->server;
            if ($server === null) {
                throw new RuntimeException(__('This Odoo service has no server.'));
            }

            $remoteDir = '/tmp/gpsh-migrate-'.$migration->uuid;

            OdooGit::whileServerIsFree($server, function () use ($server, $service, $databasePath, $filestorePath, $addonsPath, $remoteDir, $migration, $isZip, $hadOdoo, &$step, &$stopped): void {
                $needsVector = $isZip && $this->backupNeedsVector($migration, $databasePath);
                if ($needsVector) {
                    $this->ensurePgvector($service, $migration);
                }
                $this->startOdooIfNeeded($service);
                if ($needsVector) {
                    $this->waitForVectorExtension($service, $migration);
                }

                // Never replace a database without a copy in Backups first. A failed copy stops here.
                // The copy runs after the start: a stopped environment has no container to copy from.
                if ($hadOdoo) {
                    $migration->log(__('Saving a safety backup of the current database before replacing it.'));
                    $safety = OdooZipBackup::safetyBackup($service);
                    $migration->log($safety instanceof OdooBackup
                        ? __('Safety backup saved in Backups. Restore it there to undo this migration.')
                        : __('This environment has no database yet. No safety backup needed.'));
                }
                $migration->markStep('prepare', 'success', __('Odoo is running.'));

                $step = 'upload';
                $migration->markStep('upload', 'running', __('Copying the backup to the server.'));
                instant_remote_process(['mkdir -p '.escapeshellarg($remoteDir)], $server);
                if ($isZip) {
                    instant_scp($databasePath, $remoteDir.'/'.$migration->uuid.'.zip', $server);
                } else {
                    instant_scp($databasePath, $remoteDir.'/database.dump', $server);
                    instant_scp((string) $filestorePath, $remoteDir.'/filestore.tar.gz', $server);
                }
                if ($addonsPath !== null) {
                    instant_scp($addonsPath, $remoteDir.'/addons.zip', $server);
                }
                $migration->markStep('upload', 'success', __('Backup copied (:size).', ['size' => OdooZipBackup::humanSize((int) filesize($databasePath))]));

                $stopped = OdooGit::stopStagingBeforeRestore($service);
                if ($isZip) {
                    $commands = OdooZipBackup::restoreCommands($service, $remoteDir.'/'.$migration->uuid.'.zip');
                    $cleanup = array_pop($commands);
                    [$mkdir, $unpack, $recreate, $restore, $filestore] = $commands;

                    $step = 'database';
                    $migration->markStep('database', 'running', __('Unpacking the zip and splitting dump.sql from the filestore.'));
                    instant_remote_process([$mkdir, $unpack], $server);
                    $migration->log(__('Replacing the database with dump.sql.'));
                    instant_remote_process([$recreate, $restore], $server);
                    $migration->markStep('database', 'success', __('Database restored.'));

                    $step = 'filestore';
                    $migration->markStep('filestore', 'running', __('Copying :count filestore files.', ['count' => (int) data_get($migration->meta, 'manifest.filestore_files', 0)]));
                    instant_remote_process([$filestore, $cleanup], $server);
                    $migration->markStep('filestore', 'success', __('Filestore restored.'));
                } else {
                    $pg = escapeshellarg('postgresql-'.$service->uuid);
                    $volume = OdooAddons::filestoreVolume($service);

                    $step = 'database';
                    $migration->markStep('database', 'running', __('Restoring the database dump.'));
                    instant_remote_process([
                        'docker exec '.$pg.' sh -c '.escapeshellarg('psql -U "$POSTGRES_USER" -d postgres -v ON_ERROR_STOP=1 -c "SELECT 1" >/dev/null'),
                        'docker exec -i '.$pg.' sh -c '.escapeshellarg('(gunzip -cf 2>/dev/null || cat) | psql -U "$POSTGRES_USER" -d "${POSTGRES_DB:-postgres}"').' < '.escapeshellarg($remoteDir.'/database.dump'),
                    ], $server);
                    $migration->markStep('database', 'success', __('Database restored.'));

                    $step = 'filestore';
                    $migration->markStep('filestore', 'running', __('Unpacking the filestore archive.'));
                    instant_remote_process([
                        'docker run --rm -v '.escapeshellarg($volume).':/target -v '.escapeshellarg($remoteDir).':/source:ro alpine sh -c '.escapeshellarg(
                            'set -e; mkdir -p /tmp/in /target/filestore /target/sessions; '.
                            '(tar -xzf /source/filestore.tar.gz -C /tmp/in || tar -xf /source/filestore.tar.gz -C /tmp/in); '.
                            'if [ -d /tmp/in/filestore ]; then cp -a /tmp/in/filestore/. /target/filestore/; '.
                            'elif [ -d /tmp/in ]; then cp -a /tmp/in/. /target/filestore/; fi; '.
                            'chown -R 101:101 /target 2>/dev/null || true'
                        ),
                    ], $server);
                    $migration->markStep('filestore', 'success', __('Filestore restored.'));
                }

                $step = 'modules';
                if ($addonsPath !== null) {
                    $migration->markStep('modules', 'running', __('Unpacking the modules zip into /mnt/extra-addons.'));
                    instant_remote_process([
                        'mkdir -p '.escapeshellarg($remoteDir),
                        ...OdooAddons::unpackArchiveCommands($service, $remoteDir),
                    ], $server);
                    $migration->markStep('modules', 'success', __('Modules installed from the zip.'));
                } elseif (filled($migration->git_repository)) {
                    $migration->markStep('modules', 'running', __('Cloning :repository.', ['repository' => $migration->git_repository]));
                    // Store the repository on this environment only, so the project and its other environments keep theirs.
                    $environmentBranch = $service->environment?->odooBranch;
                    $profile = $migration->project->odooProfile;
                    if ($environmentBranch !== null) {
                        $environmentBranch->update([
                            'git_repository' => $migration->git_repository,
                            'github_app_id' => $environmentBranch->github_app_id ?? $profile?->github_app_id,
                        ]);
                    } elseif ($profile !== null) {
                        $profile->git_repository = $migration->git_repository;
                        $profile->save();
                    }
                    OdooGit::cloneIntoService($service);
                    $migration->markStep('modules', 'success', __('Modules cloned from GitHub.'));
                } elseif ($service->environment !== null && ($branch = OdooGit::followedBranch($service->environment)) !== null) {
                    $migration->markStep('modules', 'skipped', __('No modules from this migration. This environment follows the branch :branch, so its modules are cloned when Odoo restarts.', ['branch' => $branch]));
                } else {
                    $migration->markStep('modules', 'skipped', __('No custom modules to install.'));
                }
                instant_remote_process(['rm -rf '.escapeshellarg($remoteDir)], $server, false);

                $step = 'start';
                $migration->markStep('start', 'running', __('Restarting Odoo.'));
                EnsureOdooBackupSchedules::forService($service, $migration->project->team?->getodooPlan);
                OdooGit::startIfPossible($service);
                $migration->markStep('start', 'success', __('Odoo is up with the restored data.'));
            });

            $migration->update(['status' => 'complete', 'environment_id' => $target->id]);
            Storage::disk('local')->deleteDirectory($migration->storageDirectory());
            OdooAuditLog::write($migration->user_id, $migration->project_id, $target->id, 'odoo.migrate.sh', 'finished', [
                'migration_id' => $migration->id,
                'environment' => $target->name,
                'git_repository' => $migration->git_repository,
                'addons_zip' => $migration->hasAddonsZip(),
            ]);
        } catch (Throwable $exception) {
            if ($stopped) {
                OdooGit::startIfPossible($service);
            }
            $migration->markStep($step, 'error', $exception->getMessage());
            $migration->update([
                'status' => 'failed',
                'error' => $exception->getMessage(),
            ]);
            OdooAuditLog::write($migration->user_id, $migration->project_id, null, 'odoo.migrate.sh', 'failed', [
                'migration_id' => $migration->id,
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    private function ensureOdooService(Environment $target, Project $project): Service
    {
        $existing = $target->services->first(fn ($row): bool => $row->supportsOdooJupyter());
        if ($existing instanceof Service) {
            return $existing;
        }

        $production = $project->productionEnvironment();
        $original = $production?->services->first(fn ($row): bool => $row->supportsOdooJupyter());
        if ($original instanceof Service) {
            $original->loadMissing('environment_variables');
            $copy = $original->replicate();
            $copy->uuid = new_public_id();
            $copy->environment_id = $target->id;
            $copy->config_hash = null;
            $copy->name = 'odoo-'.$target->name;
            $copy->created_by = $original->created_by;
            $copy->save();

            foreach ($original->environment_variables as $variable) {
                $cloned = $variable->replicate();
                $cloned->uuid = new_public_id();
                $cloned->resourceable_id = $copy->id;
                $cloned->resourceable_type = $copy->getMorphClass();
                $cloned->save();
            }

            OdooGit::assignCopiedBranch($copy->fresh() ?? $copy);
            $target->unsetRelation('services');

            return $copy->fresh() ?? $copy;
        }

        $destination = OdooGit::firstLaunchDestination();
        if ($destination === null) {
            throw new RuntimeException(__('No server is available to create Odoo for this environment.'));
        }

        $version = (string) ($project->odooProfile?->odoo_version ?: '18');
        $templates = get_service_templates();
        $encoded = data_get($templates, 'odoo.compose');
        $compose = is_string($encoded) && $encoded !== '' ? base64_decode($encoded) : OdooComposeTemplate::defaultCompose($version);
        $saved = OdooComposeTemplate::composeFor($version);
        $compose = $saved ?? (is_string($compose) ? OdooVersion::apply($compose, $version) : null);
        if (! is_string($compose) || $compose === '') {
            throw new RuntimeException(__('Odoo has no compose template for this version.'));
        }

        $service = new Service([
            'docker_compose_raw' => $compose,
            'environment_id' => $target->id,
            'service_type' => 'odoo',
            'server_id' => $destination->server_id,
            'destination_id' => $destination->id,
            'destination_type' => $destination->getMorphClass(),
            'jupyter_enabled' => true,
        ]);
        if (in_array('odoo', NEEDS_TO_CONNECT_TO_PREDEFINED_NETWORK, true)) {
            $service->connect_to_docker_network = true;
        }
        $service->save();
        $service->name = 'odoo-'.$service->uuid;
        $service->save();

        $envs = data_get($templates, 'odoo.envs');
        if (is_string($envs) && $envs !== '') {
            collect(preg_split("/\r\n|\r|\n/", base64_decode($envs)))
                ->filter(fn ($line): bool => is_string($line) && str_contains($line, '='))
                ->each(function (string $line) use ($service): void {
                    $key = str($line)->before('=')->value();
                    $value = str($line)->after('=')->value();
                    if ($key === '' || $value === '') {
                        return;
                    }
                    EnvironmentVariable::create([
                        'key' => $key,
                        'value' => $value,
                        'resourceable_id' => $service->id,
                        'resourceable_type' => $service->getMorphClass(),
                        'is_preview' => false,
                    ]);
                });
        }

        $service->parse(isNew: true);
        applyServiceApplicationPrerequisites($service);
        $target->unsetRelation('services');

        return $service->fresh() ?? $service;
    }

    private function backupNeedsVector(OdooMigration $migration, string $zipPath): bool
    {
        $known = data_get($migration->meta, 'manifest.needs_vector');
        if (is_bool($known)) {
            return $known;
        }

        return OdooZipBackup::inspect($zipPath)['needs_vector'];
    }

    /**
     * The backup uses pgvector (Odoo AI). Move the database container to pgvector/pgvector:pgN
     * and restart it; the Odoo database is replaced right after, so its indexes are rebuilt.
     */
    private function ensurePgvector(Service $service, OdooMigration $migration): void
    {
        $compose = (string) $service->docker_compose_raw;
        $updated = OdooComposeTemplate::withPgvector($compose);
        if ($updated !== $compose) {
            $migration->log(__('The backup uses the "vector" extension. Switching the database to the pgvector image.'));
            $service->docker_compose_raw = $updated;
            $service->save();
            $service->parse();
            $service->refresh();
        }

        // The compose may already say pgvector while the old container still runs (an earlier try).
        $server = $service->destination?->server;
        if ($server !== null && str_ends_with(trim((string) instant_remote_process([self::vectorCheckCommand($service)], $server, false)), 'vector-ready')) {
            return;
        }

        $migration->log(__('Recreating the database container with the pgvector image.'));
        OdooGit::useHttps($service);
        StartService::run($service, pullLatestImages: false);
        // Odoo may answer while the old database container is still up, so wait for the extension itself.
        $this->waitForVectorExtension($service, $migration);
    }

    /**
     * Poll the database container until "vector" is installable (new image pulled and recreated).
     */
    private function waitForVectorExtension(Service $service, OdooMigration $migration, int $timeoutSeconds = 1200): void
    {
        $server = $service->destination?->server;
        if ($server === null) {
            throw new RuntimeException(__('This Odoo service has no server.'));
        }

        $check = self::vectorCheckCommand($service);
        $deadline = time() + $timeoutSeconds;
        do {
            $answer = trim((string) instant_remote_process([$check], $server, false));
            if (str_ends_with($answer, 'vector-ready')) {
                $migration->log(__('The database now has the "vector" extension.'));

                return;
            }
            sleep(5);
        } while (time() < $deadline);

        throw new RuntimeException(__('The database did not switch to the pgvector image in time. Restart the instance and try the restore again.'));
    }

    public static function vectorCheckCommand(Service $service): string
    {
        $pg = escapeshellarg('postgresql-'.$service->uuid);

        return 'docker exec '.$pg.' sh -c '.escapeshellarg(
            'pg_isready -U "$POSTGRES_USER" -q && psql -U "$POSTGRES_USER" -d postgres -tAc "SELECT 1 FROM pg_available_extensions WHERE name = \'vector\'" | grep -q 1 && echo vector-ready'
        ).' 2>/dev/null || true';
    }

    private function startOdooIfNeeded(Service $service): void
    {
        if (OdooGit::loginAnswers($service)) {
            return;
        }

        OdooGit::useHttps($service);
        $activity = StartService::run($service, pullLatestImages: false);
        $this->waitForServiceStart($activity, $service);
    }

    private function waitForServiceStart(mixed $activity, Service $service): void
    {
        if (! $activity instanceof Activity) {
            if (OdooGit::loginAnswers($service)) {
                return;
            }

            throw new RuntimeException(__('Odoo did not start on the target environment.'));
        }

        $deadline = time() + 1800;
        while (time() < $deadline) {
            $status = RunRemoteProcess::readStatus($activity);
            if ($status === ProcessStatus::FINISHED->value) {
                return;
            }
            if (in_array($status, [ProcessStatus::ERROR->value, ProcessStatus::KILLED->value, ProcessStatus::CANCELLED->value], true)) {
                if (OdooGit::loginAnswers($service)) {
                    return;
                }

                throw new RuntimeException(__('Odoo did not start on the target environment.'));
            }
            if (OdooGit::loginAnswers($service)) {
                return;
            }
            sleep(5);
        }

        if (OdooGit::loginAnswers($service)) {
            return;
        }

        throw new RuntimeException(__('Odoo did not start on the target environment.'));
    }
}
