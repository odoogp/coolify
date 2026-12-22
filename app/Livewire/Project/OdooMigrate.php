<?php

namespace App\Livewire\Project;

use App\Domain\Odoo\OdooAbilities;
use App\Http\Controllers\OdooMigrationUploadController;
use App\Jobs\MigrateOdooShJob;
use App\Models\Environment;
use App\Models\OdooMigration;
use App\Models\Project;
use App\Support\OdooGit;
use App\Support\OdooZipBackup;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use RuntimeException;

class OdooMigrate extends Component
{
    use AuthorizesRequests;
    use WithFileUploads;

    public const NEW_ENVIRONMENT = 'new';

    public Project $project;

    public Environment $environment;

    public string $gitRepository = '';

    public string $environmentId = '';

    public $databaseDump = null;

    public $filestoreArchive = null;

    public $addonsZip = null;

    public ?int $migrationId = null;

    /** Where the custom modules come from: none, github or zip. */
    public string $modulesSource = 'none';

    public function mount(string $project_uuid, string $environment_uuid): void
    {
        $this->project = Project::query()->where('uuid', $project_uuid)->firstOrFail();
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $this->environment = $this->project->environments()->where('uuid', $environment_uuid)->firstOrFail();

        $profile = $this->project->odooProfile;
        abort_unless($profile !== null, 404);
        $this->environmentId = (string) $this->environment->id;
        // Each environment can follow its own repository; the project one is only the fallback.
        $this->gitRepository = (string) (OdooGit::environmentGitRepository($this->environment) ?? '');

        // The wizard restores into the environment the user is in; earlier runs elsewhere stay there.
        $latest = OdooMigration::query()
            ->where('project_id', $this->project->id)
            ->where('environment_id', $this->environment->id)
            ->latest('id')
            ->first();
        $this->migrationId = $latest?->id;
        $this->modulesSource = match (true) {
            filled($latest?->addons_disk_path) => 'zip',
            filled($latest?->git_repository) => 'github',
            $latest === null && $this->gitRepository !== '' => 'github',
            default => 'none',
        };
    }

    public function saveRepository(): void
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $this->validate([
            'gitRepository' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/'],
            'environmentId' => ['required', Rule::in($this->allowedEnvironmentValues())],
        ]);

        try {
            $environmentId = $this->resolveTargetEnvironmentId();
        } catch (RuntimeException $exception) {
            $this->addError('environmentId', $exception->getMessage());

            return;
        }

        $migration = $this->draft();
        $migration->update([
            'git_repository' => trim($this->gitRepository) !== '' ? trim($this->gitRepository) : null,
            'odoo_version' => $this->project->odooProfile?->odoo_version,
            'environment_id' => $environmentId,
        ]);
        $this->migrationId = $migration->id;
        $this->dispatch('success', __('Repository and target environment saved.'));
    }

    public function uploadFiles(): void
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $this->validate([
            'environmentId' => ['required', Rule::in($this->allowedEnvironmentValues())],
            'databaseDump' => ['required', 'file', 'max:51200'],
            'filestoreArchive' => ['required', 'file', 'max:51200'],
            'addonsZip' => ['nullable', 'file', 'max:51200'],
        ]);

        try {
            $environmentId = $this->resolveTargetEnvironmentId();
        } catch (RuntimeException $exception) {
            $this->addError('environmentId', $exception->getMessage());

            return;
        }

        $migration = $this->draft();
        $base = $migration->storageDirectory();
        $databasePath = $this->databaseDump->storeAs($base, 'database.dump', 'local');
        $filestorePath = $this->filestoreArchive->storeAs($base, 'filestore.tar.gz', 'local');
        $addonsPath = null;
        $addonsName = null;
        if ($this->addonsZip !== null) {
            $addonsPath = $this->addonsZip->storeAs($base, 'addons.zip', 'local');
            $addonsName = $this->addonsZip->getClientOriginalName();
        }

        $migration->update([
            'status' => 'files_ready',
            'environment_id' => $environmentId,
            'database_disk_path' => $databasePath,
            'filestore_disk_path' => $filestorePath,
            'database_original_name' => $this->databaseDump->getClientOriginalName(),
            'filestore_original_name' => $this->filestoreArchive->getClientOriginalName(),
            'addons_disk_path' => $addonsPath,
            'addons_original_name' => $addonsName,
            'git_repository' => trim($this->gitRepository) !== '' ? trim($this->gitRepository) : $migration->git_repository,
            'error' => null,
        ]);
        $this->migrationId = $migration->id;
        $this->databaseDump = null;
        $this->filestoreArchive = null;
        if ($addonsPath !== null) {
            $this->modulesSource = 'zip';
        }
        $this->addonsZip = null;
        $this->dispatch('success', __('Migration files uploaded.'));
    }

    /**
     * Take the zip the browser sent in chunks (dump.sql + filestore/ + manifest.json) and keep it for the restore.
     */
    public function attachBackupZip(string $uploadId, string $name): void
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $this->resetErrorBag('backupZip');

        if (preg_match('/^[0-9a-fA-F-]{36}$/', $uploadId) !== 1) {
            $this->addError('backupZip', __('The upload did not finish. Try again.'));

            return;
        }

        $disk = Storage::disk('local');
        $part = OdooMigrationUploadController::partPath($this->project, $uploadId);
        if (! $disk->exists($part)) {
            $this->addError('backupZip', __('The upload did not finish. Try again.'));

            return;
        }

        try {
            $summary = OdooZipBackup::inspect($disk->path($part));
        } catch (RuntimeException $exception) {
            $disk->delete([$part, $part.'.next']);
            $this->addError('backupZip', $exception->getMessage());

            return;
        }

        $projectMajor = (int) preg_replace('/\D.*$/', '', (string) $this->project->odooProfile?->odoo_version);
        if ($summary['major'] !== null && $projectMajor > 0 && $summary['major'] !== $projectMajor) {
            $disk->delete([$part, $part.'.next']);
            $this->addError('backupZip', __('This backup is from Odoo :backup and this project runs Odoo :project. Upgrade the database first or choose a project on Odoo :backup.', [
                'backup' => $summary['major'],
                'project' => $projectMajor,
            ]));

            return;
        }

        $migration = $this->draft();
        $base = $migration->storageDirectory();
        $destination = $base.'/backup.zip';
        $disk->makeDirectory($base);
        $disk->delete($destination);
        $disk->move($part, $destination);
        $disk->delete($part.'.next');
        if (filled($migration->filestore_disk_path)) {
            $disk->delete((string) $migration->filestore_disk_path);
        }

        $migration->update([
            'status' => 'files_ready',
            'database_disk_path' => $destination,
            'database_original_name' => mb_substr(basename($name), 0, 191),
            'filestore_disk_path' => null,
            'filestore_original_name' => null,
            'error' => null,
            'meta' => [
                'format' => OdooMigration::FORMAT_ODOO_ZIP,
                'size' => $disk->size($destination),
                'manifest' => $summary,
            ],
        ]);
        $this->migrationId = $migration->id;
        $this->dispatch('success', __('Backup ready to restore.'));
    }

    public function removeBackupZip(): void
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $migration = $this->draft();
        if (in_array($migration->status, ['queued', 'running'], true)) {
            return;
        }
        if (filled($migration->database_disk_path)) {
            Storage::disk('local')->delete((string) $migration->database_disk_path);
        }
        $migration->update([
            'status' => 'draft',
            'database_disk_path' => null,
            'database_original_name' => null,
            'meta' => null,
        ]);
    }

    public function uploadAddons(): void
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $this->validate(['addonsZip' => ['required', 'file', 'max:256000']]);

        $migration = $this->draft();
        $base = $migration->storageDirectory();
        $migration->update([
            'addons_disk_path' => $this->addonsZip->storeAs($base, 'addons.zip', 'local'),
            'addons_original_name' => $this->addonsZip->getClientOriginalName(),
        ]);
        $this->addonsZip = null;
        $this->modulesSource = 'zip';
        $this->migrationId = $migration->id;
        $this->dispatch('success', __('Modules zip uploaded.'));
    }

    public function removeAddons(): void
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $migration = $this->draft();
        if (filled($migration->addons_disk_path)) {
            Storage::disk('local')->delete((string) $migration->addons_disk_path);
        }
        $migration->update(['addons_disk_path' => null, 'addons_original_name' => null]);
    }

    /** Start over after a finished or failed run, keeping the target environment. */
    public function newMigration(): void
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $this->migrationId = null;
    }

    public function start(): void
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $this->validate([
            'environmentId' => ['required', Rule::in($this->allowedEnvironmentValues())],
        ]);

        try {
            $environmentId = $this->resolveTargetEnvironmentId();
        } catch (RuntimeException $exception) {
            $this->addError('environmentId', $exception->getMessage());

            return;
        }

        $migration = $this->draft();
        if (! $migration->hasFiles()) {
            $this->dispatch('error', __('Upload the Odoo backup zip first.'));

            return;
        }
        if (! $migration->filesAreOnDisk()) {
            $migration->update([
                'status' => 'draft',
                'database_disk_path' => null,
                'database_original_name' => null,
                'filestore_disk_path' => null,
                'filestore_original_name' => null,
                'addons_disk_path' => null,
                'addons_original_name' => null,
                'meta' => null,
            ]);
            $this->addError('backupZip', __('The uploaded backup is no longer on the server (Coolify was restarted or updated). Upload it again.'));

            return;
        }

        $this->validate([
            'modulesSource' => ['required', Rule::in(['none', 'github', 'zip'])],
            'gitRepository' => $this->modulesSource === 'github'
                ? ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/']
                : ['nullable'],
        ]);
        if ($this->modulesSource === 'zip' && ! $migration->hasAddonsZip()) {
            $this->addError('addonsZip', __('Upload the modules zip or choose another option.'));

            return;
        }
        if ($this->modulesSource !== 'zip' && $migration->hasAddonsZip()) {
            Storage::disk('local')->delete((string) $migration->addons_disk_path);
            $migration->update(['addons_disk_path' => null, 'addons_original_name' => null]);
        }
        $repository = $this->modulesSource === 'github' ? trim($this->gitRepository) : null;

        $meta = (array) ($migration->meta ?? []);
        unset($meta['steps'], $meta['log']);
        $migration->update([
            'status' => 'queued',
            'error' => null,
            'meta' => $meta,
            'environment_id' => $environmentId,
            'git_repository' => $repository,
            'user_id' => auth()->id(),
        ]);
        MigrateOdooShJob::dispatch($migration->id);
        $this->migrationId = $migration->id;
        $this->dispatch('success', __('Migration queued. We create Odoo on a new environment if needed, then restore dump and filestore.'));
    }

    public function connectGithub(): mixed
    {
        $this->authorize('update', $this->project);
        $this->guardAccess();
        $githubApp = OdooGit::beginConnect($this->project, 'project.odoo.migrate', [
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $this->environment->uuid,
        ]);
        if (filled($githubApp->installation_id) && filled($githubApp->private_key_id)) {
            $this->dispatch('success', __('GitHub is already connected.'));

            return null;
        }
        if (filled($githubApp->app_id)) {
            return redirect()->away(getInstallationPath($githubApp));
        }

        return redirect()->route('source.github.show', ['github_app_uuid' => $githubApp->uuid]);
    }

    public function render()
    {
        $this->project->loadMissing('team.getodooPlan', 'odooProfile', 'environments.services');
        $migration = $this->migrationId
            ? OdooMigration::query()->find($this->migrationId)
            : null;
        $githubReady = OdooGit::connectedApps($this->project->team_id)->isNotEmpty();

        return view('livewire.project.odoo-migrate', [
            'migration' => $migration,
            'githubReady' => $githubReady,
            'followedBranch' => OdooGit::followedBranch($this->environment),
            'plan' => $this->project->team?->getodooPlan,
            'environmentChoices' => $this->environmentChoices(),
            'service' => $this->environment->services->first(fn ($row): bool => $row->supportsOdooJupyter()),
            'backupSize' => $migration && data_get($migration->meta, 'size') ? OdooZipBackup::humanSize((int) data_get($migration->meta, 'size')) : null,
            'chunkUrl' => route('project.odoo.migrate.upload', [
                'project_uuid' => $this->project->uuid,
                'environment_uuid' => $this->environment->uuid,
            ]),
        ]);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function environmentChoices(): array
    {
        // Only the environment the user opened the wizard from: picking another one by mistake overwrites its data.
        $service = $this->environment->services->first(fn ($row): bool => $row->supportsOdooJupyter());
        $label = $this->environment->name;
        if ($service === null) {
            $label .= ' · '.__('Odoo will be created');
        }

        return [['value' => (string) $this->environment->id, 'label' => $label]];
    }

    /**
     * @return list<string>
     */
    private function allowedEnvironmentValues(): array
    {
        return collect($this->environmentChoices())->pluck('value')->map(fn ($id): string => (string) $id)->all();
    }

    private function resolveTargetEnvironmentId(): int
    {
        if ($this->environmentId !== self::NEW_ENVIRONMENT) {
            return (int) $this->environmentId;
        }

        if (! $this->project->canCreateStagingEnvironment()) {
            throw new RuntimeException(__('To create another environment, contact an advisor to upgrade your plan.'));
        }

        $environment = $this->project->createNextStagingEnvironment();
        $this->environmentId = (string) $environment->id;
        $this->project->load('environments.services');

        return (int) $environment->id;
    }

    private function draft(): OdooMigration
    {
        if ($this->migrationId) {
            $existing = OdooMigration::query()
                ->whereKey($this->migrationId)
                ->where('project_id', $this->project->id)
                ->first();
            if ($existing !== null && ! in_array($existing->status, ['complete', 'failed'], true)) {
                return $existing;
            }
        }

        $migration = OdooMigration::query()->create([
            'project_id' => $this->project->id,
            'environment_id' => $this->environmentId !== self::NEW_ENVIRONMENT && filled($this->environmentId)
                ? (int) $this->environmentId
                : null,
            'team_id' => $this->project->team_id,
            'user_id' => auth()->id(),
            'status' => 'draft',
            'odoo_version' => $this->project->odooProfile?->odoo_version,
            'git_repository' => trim($this->gitRepository) !== '' ? trim($this->gitRepository) : null,
        ]);
        $this->migrationId = $migration->id;

        return $migration;
    }

    private function guardAccess(): void
    {
        $user = auth()->user();
        if ($user === null || ! OdooAbilities::allows($user, (int) $this->project->team_id, 'odoo.project.update')) {
            abort(403);
        }
    }
}
