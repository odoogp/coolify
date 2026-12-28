<?php

use App\Http\Controllers\OdooMigrationUploadController;
use App\Jobs\MigrateOdooShJob;
use App\Livewire\Project\OdooMigrate;
use App\Models\GetOdooPlan;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\OdooComposeTemplate;
use App\Models\OdooMigration;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Support\GetOdooBackupFrequency;
use App\Support\OdooGit;
use App\Support\OdooZipBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    seedOdooComposeVersions();

    $this->owner = User::factory()->create();
    $plan = GetOdooPlan::query()->create([
        'name' => 'Migrate plan',
        'price' => 0,
        'currency' => 'USD',
        'is_active' => true,
        'includes_migration' => true,
        'backup_frequency' => GetOdooBackupFrequency::DAILY,
        'backup_retention_days' => 7,
    ]);
    $this->team = Team::factory()->create(['getodoo_plan_id' => $plan->id]);
    $this->owner->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->project->enableOdoo('18');
    $this->environment = $this->project->productionEnvironment()
        ?? $this->project->environments()->orderBy('id')->firstOrFail();
});

/**
 * Build an Odoo-style backup zip (dump.sql + filestore/ + manifest.json) and return its bytes.
 */
function odooBackupZipBytes(?string $version = '18.0', bool $withDump = true): string
{
    $path = tempnam(sys_get_temp_dir(), 'odoozip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    if ($withDump) {
        $zip->addFromString('dump.sql', "CREATE TABLE demo (id int);\n");
    }
    $zip->addFromString('filestore/ab/abcdef', 'one');
    $zip->addFromString('filestore/cd/cdef01', 'two');
    if ($version !== null) {
        $zip->addFromString('manifest.json', json_encode(['db_name' => 'acme', 'version' => $version]));
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

function uploadOdooZipInChunks(object $test, string $bytes, string $uploadId, int $parts = 2): void
{
    $size = (int) ceil(strlen($bytes) / $parts);
    for ($index = 0; $index < $parts; $index++) {
        $test->post(route('project.odoo.migrate.upload', [
            'project_uuid' => $test->project->uuid,
            'environment_uuid' => $test->environment->uuid,
        ]), [
            'upload_id' => $uploadId,
            'index' => $index,
            'total' => $parts,
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', substr($bytes, $index * $size, $size)),
        ], ['Accept' => 'application/json'])->assertOk()->assertJson(['received' => $index + 1]);
    }
}

it('reads an Odoo backup zip without unpacking it', function () {
    $path = tempnam(sys_get_temp_dir(), 'odoozip');
    file_put_contents($path, odooBackupZipBytes('saas~18.2'));

    $summary = OdooZipBackup::inspect($path);

    expect(OdooZipBackup::humanSize(1536))->toBe('1.5 KB')
        ->and($summary['db_name'])->toBe('acme')
        ->and($summary['major'])->toBe(18)
        ->and($summary['filestore_files'])->toBe(2)
        ->and($summary['dump_bytes'])->toBeGreaterThan(0);
    unlink($path);
});

it('refuses a zip without dump.sql', function () {
    $path = tempnam(sys_get_temp_dir(), 'odoozip');
    file_put_contents($path, odooBackupZipBytes(withDump: false));

    expect(fn () => OdooZipBackup::inspect($path))->toThrow(RuntimeException::class);
    unlink($path);
});

it('joins chunks in order and rejects a chunk that skips ahead', function () {
    Storage::fake('local');
    $bytes = odooBackupZipBytes();
    $uploadId = (string) Str::uuid();

    uploadOdooZipInChunks($this, $bytes, $uploadId, 3);

    $part = OdooMigrationUploadController::partPath($this->project, $uploadId);
    expect(Storage::disk('local')->get($part))->toBe($bytes);

    $this->post(route('project.odoo.migrate.upload', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ]), [
        'upload_id' => (string) Str::uuid(),
        'index' => 2,
        'total' => 3,
        'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'x'),
    ], ['Accept' => 'application/json'])->assertStatus(409);
});

it('blocks the chunk upload for a project of another team', function () {
    Storage::fake('local');
    $other = Project::factory()->create(['team_id' => Team::factory()->create()->id]);
    $environment = $other->environments()->firstOrFail();

    $this->post(route('project.odoo.migrate.upload', [
        'project_uuid' => $other->uuid,
        'environment_uuid' => $environment->uuid,
    ]), [
        'upload_id' => (string) Str::uuid(),
        'index' => 0,
        'total' => 1,
        'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', 'x'),
    ], ['Accept' => 'application/json'])->assertForbidden();
});

it('keeps the uploaded zip as one backup and queues the restore', function () {
    Queue::fake();
    Storage::fake('local');
    $uploadId = (string) Str::uuid();
    uploadOdooZipInChunks($this, odooBackupZipBytes(), $uploadId);

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->call('attachBackupZip', $uploadId, 'acme_2026-12-14.zip')
        ->assertHasNoErrors()
        ->assertSee('acme_2026-12-14.zip')
        ->assertSee('data-odoo-backup-summary', false)
        ->call('start')
        ->assertDispatched('success');

    $migration = OdooMigration::query()->where('project_id', $this->project->id)->firstOrFail();
    expect($migration->isOdooZip())->toBeTrue()
        ->and($migration->hasFiles())->toBeTrue()
        ->and($migration->filestore_disk_path)->toBeNull()
        ->and($migration->status)->toBe('queued')
        ->and(data_get($migration->meta, 'manifest.filestore_files'))->toBe(2);
    Storage::disk('local')->assertExists($migration->database_disk_path);
    Storage::disk('local')->assertMissing(OdooMigrationUploadController::partPath($this->project, $uploadId));
    Queue::assertPushed(MigrateOdooShJob::class);
});

it('refuses a backup from another Odoo version', function () {
    Storage::fake('local');
    $uploadId = (string) Str::uuid();
    uploadOdooZipInChunks($this, odooBackupZipBytes('17.0'), $uploadId);

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->call('attachBackupZip', $uploadId, 'old.zip')
        ->assertHasErrors('backupZip');

    expect(OdooMigration::query()->whereNotNull('database_disk_path')->exists())->toBeFalse();
});

it('shows the restore steps, progress and log while the job runs', function () {
    $migration = OdooMigration::query()->create([
        'project_id' => $this->project->id,
        'environment_id' => $this->environment->id,
        'team_id' => $this->team->id,
        'user_id' => $this->owner->id,
        'status' => 'running',
        'database_disk_path' => 'odoo-migrations/x/backup.zip',
        'database_original_name' => 'acme.zip',
        'meta' => ['format' => OdooMigration::FORMAT_ODOO_ZIP],
    ]);
    $migration->markStep('prepare', 'success', 'Odoo is running.');
    $migration->markStep('upload', 'success');
    $migration->markStep('database', 'running', 'Replacing the database with dump.sql.');

    expect($migration->progressPercent())->toBe(41);

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->assertSee('data-odoo-migrate-progress', false)
        ->assertSee('wire:poll.2s', false)
        ->assertSee(__('Restore the database'))
        ->assertSee(__('No custom modules for this migration.'))
        ->assertSee('Replacing the database with dump.sql.')
        ->assertDontSee('data-odoo-backup-zip', false);
});

it('detects a backup that needs the vector extension', function () {
    $path = tempnam(sys_get_temp_dir(), 'odoozip');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('dump.sql', "SET client_encoding = 'UTF8';\nCREATE EXTENSION IF NOT EXISTS vector WITH SCHEMA public;\n");
    $zip->close();

    expect(OdooZipBackup::inspect($path)['needs_vector'])->toBeTrue();
    file_put_contents($path, odooBackupZipBytes());
    expect(OdooZipBackup::inspect($path)['needs_vector'])->toBeFalse();
    unlink($path);
});

it('moves the Odoo database to the pgvector image of the same major', function () {
    $compose = "services:\n  odoo:\n    image: odoo:20\n  postgresql:\n    image: postgres:18-alpine\n    volumes:\n      - postgresql-data:/var/lib/postgresql/data\n";

    $updated = OdooComposeTemplate::withPgvector($compose);

    expect($updated)->toContain('image: pgvector/pgvector:pg18')
        ->and($updated)->toContain('- postgresql-data:/var/lib/postgresql'."\n")
        ->and($updated)->toContain('image: odoo:20')
        ->and(OdooComposeTemplate::withPgvector($updated))->toBe($updated);
});

it('shows only the branches that follow the same repository', function () {
    $source = file_get_contents(resource_path('views/livewire/project/service/configuration.blade.php'));

    expect($source)->toContain("strtolower(\$row['repository']) === \$currentRepository")
        ->and($source)->toContain("__('Branches of this repository')")
        ->and($source)->not->toContain("__('Branches in this project')");
});

it('restores without GitHub or modules when the user picks no custom modules', function () {
    Queue::fake();
    Storage::fake('local');
    $this->project->odooProfile->update(['git_repository' => 'acme/addons']);
    $uploadId = (string) Str::uuid();
    uploadOdooZipInChunks($this, odooBackupZipBytes(), $uploadId);

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->assertSet('modulesSource', 'github')
        ->assertSee('data-odoo-modules-source', false)
        ->assertSee(__('No custom modules'))
        ->set('modulesSource', 'none')
        ->call('attachBackupZip', $uploadId, 'acme.zip')
        ->call('start')
        ->assertHasNoErrors();

    $migration = OdooMigration::query()->where('project_id', $this->project->id)->firstOrFail();
    expect($migration->git_repository)->toBeNull()
        ->and($migration->hasAddonsZip())->toBeFalse()
        ->and($migration->status)->toBe('queued');
});

it('defaults to GitHub and warns that the followed branch is cloned anyway when no modules is picked', function () {
    $githubApp = GithubApp::create([
        'name' => 'Acme GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 456,
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);
    OdooGit::assign($this->project, $githubApp, 'acme/addons', 99, ['main'], [$this->environment->id => 'main']);
    $notice = __('This environment follows the branch :branch on GitHub. Its modules are cloned again when Odoo restarts, even with this option.', ['branch' => 'main']);

    expect(OdooGit::followedBranch($this->environment->fresh()))->toBe('main');

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->assertSet('modulesSource', 'github')
        ->assertDontSee('data-odoo-modules-branch-notice', false)
        ->set('modulesSource', 'none')
        ->assertSee('data-odoo-modules-branch-notice', false)
        ->assertSee($notice);
});

it('suggests the repository this environment follows, not the project one', function () {
    $githubApp = GithubApp::create([
        'name' => 'Acme GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 456,
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);
    OdooGit::assign($this->project, $githubApp, 'acme/addons', 99, ['main'], [$this->environment->id => 'main']);
    $this->environment->fresh()->odooBranch->update(['git_repository' => 'acme/contagp']);

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->assertSet('modulesSource', 'github')
        ->assertSet('gitRepository', 'acme/contagp');

    expect($this->project->odooProfile->fresh()->git_repository)->toBe('acme/addons');
});

it('saves the GitHub repository of a restore on the environment, not on the whole project', function () {
    $source = file_get_contents(app_path('Jobs/MigrateOdooShJob.php'));

    expect($source)->toContain('$environmentBranch->update([')
        ->and($source)->toContain("'github_app_id' => \$environmentBranch->github_app_id ?? \$profile?->github_app_id")
        ->and($source)->toContain('} elseif ($profile !== null) {');
});

it('keeps no custom modules as the default and shows no branch notice without GitHub', function () {
    expect(OdooGit::followedBranch($this->environment))->toBeNull();

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->assertSet('modulesSource', 'none')
        ->assertDontSee('data-odoo-modules-branch-notice', false);
});

it('says in the modules step that the followed branch is cloned on restart', function () {
    $source = file_get_contents(app_path('Jobs/MigrateOdooShJob.php'));

    expect($source)->toContain('OdooGit::followedBranch($service->environment)')
        ->and($source)->toContain('so its modules are cloned when Odoo restarts.');
});

it('keeps uploaded backups in a folder that survives a Coolify restart', function () {
    Queue::fake();
    Storage::fake('local');
    $uploadId = (string) Str::uuid();
    uploadOdooZipInChunks($this, odooBackupZipBytes(), $uploadId);

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])->call('attachBackupZip', $uploadId, 'acme.zip');

    $migration = OdooMigration::query()->where('project_id', $this->project->id)->firstOrFail();
    expect($migration->database_disk_path)->toStartWith('backups/odoo-migrations/')
        ->and(file_get_contents(base_path('docker-compose.prod.yml')))->toContain('/data/coolify/backups:/var/www/html/storage/app/backups');
});

it('asks to upload again instead of queueing when the backup is gone from disk', function () {
    Queue::fake();
    Storage::fake('local');
    $uploadId = (string) Str::uuid();
    uploadOdooZipInChunks($this, odooBackupZipBytes(), $uploadId);

    $component = Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])->call('attachBackupZip', $uploadId, 'acme.zip');

    $migration = OdooMigration::query()->where('project_id', $this->project->id)->firstOrFail();
    Storage::disk('local')->deleteDirectory($migration->storageDirectory());

    $component->set('modulesSource', 'none')
        ->call('start')
        ->assertHasErrors('backupZip')
        ->assertSee(__('The uploaded backup is no longer on the server (Coolify was restarted or updated). Upload it again.'));

    Queue::assertNothingPushed();
    expect($migration->fresh()->status)->toBe('draft')
        ->and($migration->fresh()->database_disk_path)->toBeNull();
});

it('asks for a repository when GitHub is chosen and for the zip when zip is chosen', function () {
    Queue::fake();
    Storage::fake('local');
    $uploadId = (string) Str::uuid();
    uploadOdooZipInChunks($this, odooBackupZipBytes(), $uploadId);

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->call('attachBackupZip', $uploadId, 'acme.zip')
        ->set('modulesSource', 'github')
        ->set('gitRepository', '')
        ->call('start')
        ->assertHasErrors('gitRepository')
        ->set('modulesSource', 'zip')
        ->call('start')
        ->assertHasErrors('addonsZip');

    Queue::assertNothingPushed();
});

it('starts Odoo without GitHub when the target environment follows no branch', function () {
    $githubApp = GithubApp::create([
        'name' => 'Acme GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 456,
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);
    $this->project->odooProfile->update(['git_repository' => null, 'github_app_id' => $githubApp->id]);
    $staging = $this->project->environments()->create(['name' => 'staging-9']);
    $staging->odooBranch()?->delete();
    $service = Service::factory()->create([
        'environment_id' => $staging->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:18\n  postgresql:\n    image: postgres:16-alpine\n",
    ]);

    expect(fn () => OdooGit::cloneIntoService($service->fresh()))->not->toThrow(RuntimeException::class);
});

it('waits for the vector extension itself, not only for Odoo to answer', function () {
    $service = Service::factory()->create(['environment_id' => $this->environment->id]);
    $command = MigrateOdooShJob::vectorCheckCommand($service);
    $source = file_get_contents(app_path('Jobs/MigrateOdooShJob.php'));

    expect($command)->toContain('postgresql-'.$service->uuid)
        ->and($command)->toContain('pg_available_extensions')
        ->and($command)->toContain('vector-ready')
        ->and($source)->toContain('$this->waitForVectorExtension($service, $migration);')
        ->and($source)->not->toContain("\$activity = StartService::run(\$service, pullLatestImages: false);\n        \$this->waitForServiceStart(\$activity, \$service);\n    }\n\n    /**\n     * Poll");
});

it('starts the target Odoo before taking the safety backup of a stopped environment', function () {
    $source = file_get_contents(app_path('Jobs/MigrateOdooShJob.php'));
    $start = strpos($source, '$this->startOdooIfNeeded($service);');
    $safety = strpos($source, 'OdooZipBackup::safetyBackup($service)');

    // A stopped container made the safety backup fail with "container ... is not running".
    expect($start)->not->toBeFalse()
        ->and($safety)->not->toBeFalse()
        ->and($start)->toBeLessThan($safety);
});
