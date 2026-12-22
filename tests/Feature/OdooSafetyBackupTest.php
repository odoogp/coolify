<?php

use App\Actions\Odoo\ProvisionOdooEnvironment;
use App\Jobs\RestoreOdooBackupJob;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\OdooBackup;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooGit;
use App\Support\OdooZipBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    seedOdooComposeVersions();

    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $owner->teams()->attach($team, ['role' => 'owner']);
    $this->actingAs($owner);
    session(['currentTeam' => $team]);

    $project = Project::factory()->create(['team_id' => $team->id]);
    $project->enableOdoo('18');
    $this->environment = $project->environments()->where('name', 'production')->first();
    $githubApp = GithubApp::create([
        'name' => 'Acme GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 456,
        'team_id' => $team->id,
        'is_public' => false,
    ]);
    OdooGit::assign($project, $githubApp, 'acme/odoo', 99, ['main'], [$this->environment->id => 'main']);

    $key = PrivateKey::factory()->create(['team_id' => $team->id]);
    $server = Server::factory()->create(['team_id' => $team->id, 'private_key_id' => $key->id]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();
    ProvisionOdooEnvironment::run($this->environment, $destination, 'odoo.cliente.com');

    $this->service = $this->environment->services()->get()->first(fn ($row): bool => $row->supportsOdooJupyter());
});

it('skips the safety backup when the environment has no database yet', function () {
    Process::fake(['*' => Process::result(output: '')]);

    expect(OdooZipBackup::safetyBackup($this->service))->toBeNull()
        ->and(OdooBackup::query()->count())->toBe(0);
});

it('saves a safety backup in Backups before a database is replaced', function () {
    Process::fake([
        '*pg_database*' => Process::result(output: '1'),
        '*test -f*' => Process::result(output: 'ok'),
        '*stat -c*' => Process::result(output: '2048'),
        '*' => Process::result(output: ''),
    ]);

    $backup = OdooZipBackup::safetyBackup($this->service);

    expect($backup)->toBeInstanceOf(OdooBackup::class)
        ->and($backup->kind)->toBe(OdooBackup::KIND_SAFETY)
        ->and($backup->status)->toBe('complete')
        ->and($backup->filesize)->toBe(2048)
        ->and($backup->environment_id)->toBe($this->environment->id);
});

it('saves a safety backup while the same job already holds the server lock', function () {
    Process::fake([
        '*pg_database*' => Process::result(output: '1'),
        '*test -f*' => Process::result(output: 'ok'),
        '*stat -c*' => Process::result(output: '2048'),
        '*' => Process::result(output: ''),
    ]);
    $server = $this->service->destination->server;

    $startedAt = microtime(true);
    $backup = OdooGit::whileServerIsFree($server, fn () => OdooZipBackup::safetyBackup($this->service));

    expect($backup)->toBeInstanceOf(OdooBackup::class)
        ->and($backup->status)->toBe('complete')
        ->and(microtime(true) - $startedAt)->toBeLessThan(5)
        ->and(Cache::lock('gpsh-host-'.$server->id, 10)->get())->toBeTrue();
});

it('stops the restore and never drops the database when the safety backup fails', function () {
    Process::fake([
        '*pg_database*' => Process::result(output: '1'),
        '*test -f*' => Process::result(output: ''),
        '*' => Process::result(output: ''),
    ]);

    $source = OdooBackup::query()->create([
        'environment_id' => $this->environment->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_MANUAL,
        'filename' => '/data/coolify/backups/odoo/test/odoo-production.zip',
        'filesize' => 1024,
    ]);

    expect(fn () => (new RestoreOdooBackupJob($source->id))->handle())->toThrow(RuntimeException::class);

    Process::assertNotRan(fn ($process): bool => str_contains(implode(' ', (array) $process->command), 'dropdb'));
    expect(OdooBackup::query()->where('kind', OdooBackup::KIND_SAFETY)->value('status'))->toBe('failed');
});

it('never prunes safety backups by retention', function () {
    Process::fake(['*' => Process::result(output: '')]);

    $safety = OdooBackup::query()->create([
        'environment_id' => $this->environment->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_SAFETY,
        'filename' => '/data/coolify/backups/odoo/test/safety.zip',
        'filesize' => 1024,
    ]);
    $safety->forceFill(['created_at' => now()->subYear()])->save();

    $old = OdooBackup::query()->create([
        'environment_id' => $this->environment->id,
        'status' => 'complete',
        'kind' => OdooBackup::KIND_MANUAL,
        'filename' => '/data/coolify/backups/odoo/test/old.zip',
        'filesize' => 1024,
    ]);
    $old->forceFill(['created_at' => now()->subYear()])->save();

    expect(OdooZipBackup::prune($this->environment, 14))->toBe(1)
        ->and(OdooBackup::query()->whereKey($safety->id)->exists())->toBeTrue()
        ->and(OdooBackup::query()->whereKey($old->id)->exists())->toBeFalse();
});
