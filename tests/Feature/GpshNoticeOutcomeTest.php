<?php

use App\Actions\Service\RestartServiceApplication;
use App\Jobs\RestartOdooBranchJob;
use App\Jobs\SettlePendingNoticesJob;
use App\Jobs\SyncOdooAddonsJob;
use App\Jobs\WatchOdooRestartJob;
use App\Livewire\GpshNoticeBell;
use App\Models\Environment;
use App\Models\GpshNotice;
use App\Models\InstanceSettings;
use App\Models\OdooEnvironmentBranch;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Services\CoolifyUpgradeStatus;
use App\Support\GpshNotices;
use App\Support\OdooGit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Cache::flush();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));

    $this->team = Team::factory()->create();
    $this->client = User::factory()->create();
    $this->client->teams()->attach($this->team, ['role' => 'owner']);

    $key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $server = Server::factory()->create(['team_id' => $this->team->id, 'private_key_id' => $key->id]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::firstOrCreate(
        ['server_id' => $server->id, 'network' => 'coolify'],
        ['uuid' => (string) Str::uuid(), 'name' => 'test-docker'],
    ));
    $project = Project::factory()->create(['name' => 'OdooGP', 'team_id' => $this->team->id]);
    $this->environment = $project->environments()->first() ?? Environment::factory()->create(['project_id' => $project->id]);
    $this->service = Service::factory()->create([
        'environment_id' => $this->environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::query()->create(['service_id' => $this->service->id, 'name' => 'odoo', 'image' => 'odoo:20']);
    $this->branch = OdooEnvironmentBranch::query()->create([
        'environment_id' => $this->environment->id,
        'service_id' => $this->service->id,
        'git_branch' => 'main',
        'status' => 'updating',
    ]);
});

function outcomeTitles(): array
{
    return GpshNotice::query()->orderBy('id')->pluck('title')->all();
}

it('watches Odoo after a push restarts it', function () {
    RestartServiceApplication::shouldRun()->once();

    (new RestartOdooBranchJob($this->branch->id))->handle();

    expect(GpshNotice::query()->sole()->progress)->toBe(GpshNotices::RESTARTING);
    Queue::assertPushed(WatchOdooRestartJob::class, fn (WatchOdooRestartJob $job): bool => $job->serviceId === $this->service->id);
});

it('says the restart failed when docker cannot restart Odoo', function () {
    RestartServiceApplication::shouldRun()->once()->andThrow(new RuntimeException('no such container'));

    expect(fn () => (new RestartOdooBranchJob($this->branch->id))->handle())->toThrow(RuntimeException::class);

    expect(outcomeTitles())->toBe([__('Odoo did not come back')])
        ->and(GpshNotice::query()->sole()->progress)->toBeNull();
    Queue::assertNotPushed(WatchOdooRestartJob::class);
});

it('replaces the restarting notice with the real result', function (string $answer, string $title, string $body) {
    Process::fake(['*' => Process::result("GPSH_ODOO:{$answer}")]);
    GpshNotices::announceRestarting($this->service);

    (new WatchOdooRestartJob($this->service->id))->handle();

    $notice = GpshNotice::query()->sole();
    expect($notice->title)->toBe(__($title))
        ->and($notice->body)->toContain(__($body, ['name' => 'OdooGP / '.$this->environment->name]))
        ->and($notice->progress)->toBeNull()
        ->and($notice->team_id)->toBe($this->team->id);
})->with([
    'ready' => ['ready', 'Odoo is accessible', ':name finished restarting and is answering.'],
    'module error' => ['error', 'Odoo did not come back', ':name restarted but answers with an error. It is usually a module in the last change. Check the logs.'],
    'down' => ['down', 'Odoo did not come back', ':name is not answering after the restart. Check the logs.'],
]);

it('reports the restart when the watcher itself is killed', function () {
    GpshNotices::announceRestarting($this->service);

    (new WatchOdooRestartJob($this->service->id))->failed(new RuntimeException('timeout'));

    expect(outcomeTitles())->toBe([__('Odoo did not come back')]);
});

it('links a failed restart to the logs', function () {
    $notice = GpshNotices::restartFailed($this->service);

    expect($notice->href())->toContain('/service/'.$this->service->uuid.'/logs')
        ->and($notice->actionLabel())->toBe(__('See logs'));
});

it('tells the client when a pushed update could not be applied', function () {
    $this->service->applications()->delete();
    $this->branch->update(['service_id' => null]);
    $this->service->update(['docker_compose_raw' => "services:\n  web:\n    image: nginx\n"]);

    expect(fn () => (new SyncOdooAddonsJob(odooEnvironmentBranchId: $this->branch->id))->handle())->toThrow(RuntimeException::class);

    $notice = GpshNotice::query()->sole();
    expect($notice->title)->toBe(__('Update did not finish'))
        ->and($notice->team_id)->toBe($this->team->id);
});

it('checks Odoo from inside its container on root and non-root servers', function (string $user) {
    $server = $this->service->destination->server;
    $server->update(['user' => $user]);
    $command = OdooGit::answersCommand($this->service, 40);

    [$line] = parseCommandsByLineForSudo(collect([$command]), $server->fresh());

    // Only "sudo" may be added: the script has to stay valid shell.
    expect($command)->toContain('odoo-'.$this->service->uuid)
        ->not->toContain('&&')->not->toContain('||')->not->toContain(' | ')
        ->and(str_replace('sudo ', '', $line))->toBe($command);
    exec('sh -n -c '.escapeshellarg($line), $output, $code);
    expect($code)->toBe(0);
})->with(['root', 'ubuntu']);

it('closes the panel update notice once the script says how it ended', function (string $content, string $title) {
    $this->travelTo('2026-12-26 12:00:00');
    GpshNotices::announceUpgradeStarted('4.4.0');
    $this->travelTo('2026-12-26 12:06:00');

    GpshNotices::settleUpgrade($content);

    expect(outcomeTitles())->toBe([__($title)])
        ->and(Cache::has('gpsh:upgrade-started'))->toBeFalse();
})->with([
    'finished, status still there' => ['6|Upgrade complete|2026-12-26T12:05:55+00:00', 'Update completed'],
    'finished, status already removed' => ["\nGPSH_UPGRADE_COMPLETED", 'Update completed'],
    'failed' => ['error|Image build failed.|2026-12-26T12:05:00+00:00', 'Update did not finish'],
]);

it('keeps waiting while the panel update runs and ignores an older result', function (string $content) {
    $this->travelTo('2026-12-26 12:00:00');
    GpshNotices::announceUpgradeStarted('4.4.0');
    $this->travelTo('2026-12-26 12:06:00');

    GpshNotices::settleUpgrade($content);

    expect(outcomeTitles())->toBe([__('Update in progress')]);
})->with([
    'building' => '3|Building coolify-custom:local|2026-12-26T12:05:00+00:00',
    'error from yesterday' => 'error|Image build failed.|2026-12-25T12:05:00+00:00',
    'nothing written yet' => '',
]);

it('never leaves a notice in progress forever', function () {
    Process::fake(['*' => Process::result('')]);
    GpshNotices::announceRestarting($this->service);
    GpshNotices::announceUpgradeStarted('4.4.0');

    $this->travel(2)->hours();
    (new SettlePendingNoticesJob)->handle();

    expect(GpshNotice::query()->whereNotNull('progress')->count())->toBe(0)
        ->and(outcomeTitles())->toEqualCanonicalizing([__('Restart not confirmed'), __('Update not confirmed')]);
});

it('checks pending notices every minute, only while there are any', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->description, 'SettlePendingNoticesJob'));

    expect($event)->not->toBeNull()
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->filtersPass(app()))->toBeFalse();

    GpshNotices::announceRestarting($this->service);

    expect($event->filtersPass(app()))->toBeTrue();
});

it('reports the same failure again when a second attempt fails', function () {
    GpshNotices::announceUpgradeStarted('4.4.0');
    GpshNotices::rememberUpgradeFailure('Image build failed.');
    GpshNotices::announceUpgradeStarted('4.4.0');
    GpshNotices::rememberUpgradeFailure('Image build failed.');

    expect(outcomeTitles())->toBe([__('Update did not finish'), __('Update did not finish')]);
});

it('shows a spinner while pending and checks more often', function () {
    $this->actingAs($this->client);
    session(['currentTeam' => $this->team]);
    GpshNotices::announceRestarting($this->service);

    Livewire::test(GpshNoticeBell::class)
        ->assertSeeHtml('data-notice-pending')
        ->assertSeeHtml('wire:poll.5s');

    GpshNotices::announce($this->service, 'accessible');

    Livewire::test(GpshNoticeBell::class)
        ->assertDontSeeHtml('data-notice-pending')
        ->assertDontSee(__('Odoo is restarting'))
        ->assertSeeHtml('wire:poll.15s');
});

it('reads how an update ended from the status file', function () {
    $since = new DateTimeImmutable('2026-12-26T12:00:00+00:00');

    expect(CoolifyUpgradeStatus::outcome('error|Disk full|2026-12-26T06:10:00-06:00', $since))->toBe(['status' => 'error', 'message' => 'Disk full'])
        ->and(CoolifyUpgradeStatus::outcome('4|Restarting|2026-12-26T06:10:00-06:00', $since))->toBeNull()
        ->and(CoolifyUpgradeStatus::outcome('garbage', $since))->toBeNull();
});
