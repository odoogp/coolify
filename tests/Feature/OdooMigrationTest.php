<?php

use App\Jobs\CreateOdooBackupJob;
use App\Jobs\MigrateOdooShJob;
use App\Jobs\RestoreOdooBackupJob;
use App\Livewire\Project\Edit;
use App\Livewire\Project\OdooBackups;
use App\Livewire\Project\OdooMigrate;
use App\Livewire\Project\Show;
use App\Models\GetOdooPlan;
use App\Models\InstanceSettings;
use App\Models\OdooBackup;
use App\Models\OdooMigration;
use App\Models\Project;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Support\GetOdooBackupFrequency;
use App\Support\OdooZipBackup;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    seedOdooComposeVersions();

    $this->owner = User::factory()->create();
    $this->plan = GetOdooPlan::query()->create([
        'name' => 'Migrate plan',
        'price' => 0,
        'currency' => 'USD',
        'is_active' => true,
        'includes_migration' => true,
        'backup_frequency' => GetOdooBackupFrequency::DAILY,
        'backup_retention_days' => 7,
    ]);
    $this->team = Team::factory()->create(['getodoo_plan_id' => $this->plan->id]);
    $this->owner->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->project->enableOdoo('18');
    $this->environment = $this->project->productionEnvironment()
        ?? $this->project->environments()->orderBy('id')->firstOrFail();
});

it('opens the migration wizard when the plan includes migration', function () {
    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Migrate'))
        ->assertSee(__('Odoo backup zip'))
        ->assertSee('data-odoo-backup-zip', false);
});

it('opens the migrator for project admins without requiring the plan flag', function () {
    $this->plan->update(['includes_migration' => false]);

    Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Where to restore'));
});

it('uploads dump, filestore and modules zip then queues the migrate job', function () {
    Queue::fake();
    Storage::fake('local');

    $component = Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->set('gitRepository', '')
        ->set('databaseDump', UploadedFile::fake()->create('db.dump', 100))
        ->set('filestoreArchive', UploadedFile::fake()->create('filestore.tar.gz', 100))
        ->set('addonsZip', UploadedFile::fake()->create('addons.zip', 100))
        ->call('uploadFiles')
        ->assertHasNoErrors()
        ->call('start')
        ->assertDispatched('success');

    $migration = OdooMigration::query()->where('project_id', $this->project->id)->first();
    expect($migration)->not->toBeNull()
        ->and($migration->status)->toBe('queued')
        ->and($migration->hasFiles())->toBeTrue()
        ->and($migration->hasAddonsZip())->toBeTrue();

    Queue::assertPushed(MigrateOdooShJob::class, fn (MigrateOdooShJob $job): bool => $job->migrationId === $migration->id);
    expect($component->get('migrationId'))->toBe($migration->id);
});

it('restores only into the environment the user is in', function () {
    Queue::fake();
    Storage::fake('local');
    $other = $this->project->environments()->create(['name' => 'odoo-other']);

    $component = Livewire::test(OdooMigrate::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->assertSee('data-odoo-migrate-target', false)
        ->assertDontSee(__('New environment (:name)', ['name' => 'staging-1']))
        ->assertDontSee('odoo-other')
        ->set('environmentId', (string) $other->id)
        ->call('start')
        ->assertHasErrors('environmentId')
        ->set('environmentId', (string) $this->environment->id)
        ->set('databaseDump', UploadedFile::fake()->create('db.dump', 100))
        ->set('filestoreArchive', UploadedFile::fake()->create('filestore.tar.gz', 100))
        ->call('uploadFiles')
        ->call('start')
        ->assertHasNoErrors();

    $migration = OdooMigration::query()->where('project_id', $this->project->id)->firstOrFail();
    expect((int) $migration->environment_id)->toBe((int) $this->environment->id)
        ->and($this->project->fresh()->environments()->where('name', 'staging-1')->exists())->toBeFalse();
});

it('lists backup frequency on the plan included items', function () {
    $labels = collect($this->plan->includedItems())->pluck('label')->all();
    expect($labels)->toContain(__('Migration help (GitHub, repository, dump + filestore)'))
        ->and($labels)->toContain(__('Automatic Odoo backups'))
        ->and($labels)->not->toContain(__('Backup retention'));
});

it('shows plan-driven odoo backups for a branch and refuses create when the plan has none', function () {
    $this->plan->update(['backup_frequency' => 'none']);
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();

    Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Want automatic backups?'))
        ->assertSee(__('Contact an advisor to add backups to your plan and protect this project.'))
        ->assertDontSee($this->plan->name)
        ->call('createBackup')
        ->assertDispatched('error');

    expect(fn () => (new CreateOdooBackupJob($production->id))->handle())
        ->toThrow(RuntimeException::class);
});

it('lets the instance owner create a manual backup when the plan has none', function () {
    Queue::fake();
    Team::factory()->create(['id' => 0]);
    $this->owner->teams()->attach(0, ['role' => 'owner']);
    $this->owner->unsetRelation('teams');
    $this->actingAs($this->owner->fresh(['teams']));
    session(['currentTeam' => $this->team]);
    $this->plan->update(['backup_frequency' => 'none']);
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();

    expect($this->owner->fresh(['teams'])->isInstanceOwner())->toBeTrue();

    Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Create Backup'))
        ->assertDontSee(__('Want automatic backups?'))
        ->call('createBackup')
        ->assertDispatched('success');

    Queue::assertPushed(CreateOdooBackupJob::class, fn (CreateOdooBackupJob $job): bool => $job->environmentId === $production->id && $job->bypassPlanRestriction === true);
});

it('lists branch backups and queues restore for a complete odoo zip', function () {
    Queue::fake();
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();
    $backup = OdooBackup::query()->create([
        'environment_id' => $production->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_AUTOMATIC,
        'filename' => '/data/coolify/backups/odoo/test/odoo-production.zip',
        'filesize' => 2048,
    ]);

    Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Create Backup'))
        ->assertSee(__('Complete'))
        ->assertSee($production->name)
        ->assertSee('odoo-backups-table-grid', false)
        ->assertSee('odoo-backup-mobile-meta', false)
        ->call('restore', $backup->id)
        ->assertDispatched('success');

    Queue::assertPushed(RestoreOdooBackupJob::class, fn (RestoreOdooBackupJob $job): bool => $job->odooBackupId === $backup->id);
});

it('shows backup times in the viewer country timezone', function () {
    $this->owner->forceFill(['country_iso' => 'GT'])->save();
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();
    $utc = Carbon::parse('2026-10-09 18:00:00', 'UTC');
    $backup = OdooBackup::query()->create([
        'environment_id' => $production->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_MANUAL,
        'filename' => '/data/coolify/backups/odoo/test/odoo-production.zip',
        'filesize' => 1024,
    ]);
    $backup->forceFill(['created_at' => $utc])->saveQuietly();

    $local = $utc->copy()->timezone('America/Guatemala')->format('Y-m-d H:i:s');

    Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Time (:timezone)', ['timezone' => 'America/Guatemala']))
        ->assertSee($local)
        ->assertDontSee(__('Time (UTC)'));
});

it('stacks odoo backup rows on small screens instead of a wide horizontal table', function () {
    $view = file_get_contents(resource_path('views/livewire/project/odoo-backups.blade.php'));
    $css = file_get_contents(resource_path('css/app.css'));

    expect($view)
        ->toContain('odoo-backups-table-grid')
        ->toContain('odoo-backup-mobile-meta')
        ->toContain('odoo-backup-actions')
        ->toContain('odoo-backup-action')
        ->toContain('backupScheduleSummary')
        ->not->toContain('min-w-[44rem]');

    expect($css)
        ->toContain('.odoo-backups-table-grid')
        ->toContain('.odoo-backups-table-grid .odoo-backup-mobile-meta')
        ->toContain('.odoo-backup-action.button')
        ->toContain('grid-column: 1 / -1')
        ->not->toContain('minmax(11rem, max-content)');
});

it('shows the plan automatic backup frequency on the backups screen', function () {
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();
    $this->plan->update([
        'backup_frequency' => GetOdooBackupFrequency::DAILY,
        'backup_retention_days' => 7,
    ]);

    Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Automatic backups: :frequency · Keep :retention', [
            'frequency' => GetOdooBackupFrequency::label(GetOdooBackupFrequency::DAILY),
            'retention' => trans_choice(':count day|:count days', 7, ['count' => 7]),
        ]))
        ->assertSee(__('Set by your plan. Contact an advisor to change how often backups run.'));
});

it('shows a running backup on screen and refuses to launch another', function () {
    Queue::fake();
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();

    $component = Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->call('createBackup')
        ->assertDispatched('success')
        ->assertSee(__('Backup in progress'))
        ->assertSee(__('In progress'))
        ->assertDontSee(__('Create Backup'))
        ->assertSee('wire:poll.3s', false)
        ->call('createBackup')
        ->assertDispatched('error', __('A backup is already in progress.'));

    $backup = OdooBackup::query()->where('environment_id', $production->id)->first();

    expect(OdooBackup::query()->where('environment_id', $production->id)->count())->toBe(1)
        ->and($backup)->not->toBeNull()
        ->and($backup->status)->toBe('pending');

    Queue::assertPushed(CreateOdooBackupJob::class, function (CreateOdooBackupJob $job) use ($production, $backup): bool {
        return $job->environmentId === $production->id && $job->backupId === $backup->id;
    });
    Queue::assertPushed(CreateOdooBackupJob::class, 1);

    $backup->update([
        'status' => 'complete',
        'filename' => '/data/coolify/backups/odoo/test/odoo-production.zip',
        'filesize' => 100,
    ]);

    $component->call('$refresh')
        ->assertSee(__('Complete'))
        ->assertSee(__('Download'))
        ->assertSee(__('Create Backup'))
        ->assertDontSee(__('Backup in progress'));
});

it('translates in-progress backup status on the branch list', function () {
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();
    OdooBackup::query()->create([
        'environment_id' => $production->id,
        'status' => 'pending',
        'kind' => OdooBackup::KIND_MANUAL,
    ]);

    Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->assertOk()
        ->assertSee(__('In progress'))
        ->assertSee(__('Saving…'))
        ->assertDontSee('pending');
});

it('offers a single odoo zip download for a complete backup', function () {
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();
    $backup = OdooBackup::query()->create([
        'environment_id' => $production->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_MANUAL,
        'filename' => '/data/coolify/backups/odoo/test/odoo-production.zip',
        'filesize' => 4096,
    ]);

    Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Download'))
        ->assertDontSee(__('Database dump'))
        ->assertDontSee(__('Filestore archive'))
        ->assertSee(route('download.odoo-backup', ['backupId' => $backup->id]), false);
});

it('lets the instance owner delete an odoo backup', function () {
    Team::factory()->create(['id' => 0]);
    $this->owner->teams()->attach(0, ['role' => 'owner']);
    $this->owner->unsetRelation('teams');
    $this->actingAs($this->owner->fresh(['teams']));
    session(['currentTeam' => $this->team]);
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();
    $backup = OdooBackup::query()->create([
        'environment_id' => $production->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_MANUAL,
        'filename' => '/data/coolify/backups/odoo/test/odoo-delete-me.zip',
        'filesize' => 128,
    ]);

    Livewire::test(OdooBackups::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ])
        ->assertOk()
        ->assertSee(__('Delete'))
        ->call('deleteBackup', $backup->id)
        ->assertDispatched('success');

    expect(OdooBackup::query()->whereKey($backup->id)->exists())->toBeFalse();
});

it('prunes odoo zip backups older than the plan retention window', function () {
    $production = $this->project->environments()->whereRaw('LOWER(name) = ?', ['production'])->first();
    $old = OdooBackup::query()->create([
        'environment_id' => $production->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_AUTOMATIC,
        'filename' => '/data/coolify/backups/odoo/test/odoo-old.zip',
        'filesize' => 10,
    ]);
    OdooBackup::query()->whereKey($old->id)->update([
        'created_at' => now()->subDays(30),
        'updated_at' => now()->subDays(30),
    ]);
    $fresh = OdooBackup::query()->create([
        'environment_id' => $production->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_AUTOMATIC,
        'filename' => '/data/coolify/backups/odoo/test/odoo-fresh.zip',
        'filesize' => 10,
    ]);

    OdooZipBackup::prune($production, 14);

    expect(OdooBackup::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(OdooBackup::query()->whereKey($fresh->id)->exists())->toBeTrue();
});

it('shows the team plan on project settings', function () {
    Livewire::test(Edit::class, ['project_uuid' => $this->project->uuid])
        ->assertOk()
        ->assertSee(__('Plan'))
        ->assertSee($this->plan->name)
        ->assertSee(__('The plan is set when the team signs up. Contact an advisor to change it.'));
});

it('puts migrate on the odoo service sidebar and not on project settings or show', function () {
    $migrateUrl = route('project.odoo.migrate', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ]);

    $service = Service::factory()->create([
        'environment_id' => $this->environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:18\n",
    ]);

    $html = view('components.service.configuration-sidebar', [
        'service' => $service->fresh(['environment.project.odooProfile']),
        'currentRoute' => 'project.service.configuration',
    ])->render();

    expect($html)->toContain(__('Migrate'))
        ->and($html)->toContain($migrateUrl);

    Livewire::test(Edit::class, ['project_uuid' => $this->project->uuid])
        ->assertOk()
        ->assertDontSeeHtml('href="'.$migrateUrl.'"');

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->assertOk()
        ->assertDontSee(__('Import a database dump and filestore into a branch of this project.'))
        ->assertDontSeeHtml('href="'.$migrateUrl.'"');
});
