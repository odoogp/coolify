<?php

use App\Livewire\Project\Show;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\CloneSpaceEstimate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    Cache::flush();

    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    $this->server->settings->update(['is_reachable' => true, 'is_usable' => true]);
    $this->project = Project::factory()->create(['team_id' => $this->team->id, 'created_by' => $this->user->id]);
    $this->production = $this->project->productionEnvironment();
});

function serviceToClone(Environment $environment, Server $server): Service
{
    return Service::factory()->create([
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'service_type' => 'nginx',
        'docker_compose_raw' => "services:\n  web:\n    image: nginx\n",
    ]);
}

/** Free disk is 40 GB of 100 GB; the volumes of the environment add up to $volumeKilobytes. */
function fakeServerSpace(string $volumeKilobytes): void
{
    Process::fake(fn ($process) => str(is_array($process->command) ? implode(' ', $process->command) : $process->command)->contains('docker inspect')
        ? Process::result($volumeKilobytes)
        : Process::result("cpu 1 0 1 8\ncpu 2 0 2 16\nMemTotal: 100 kB\nMemAvailable: 50 kB\n/dev/sda1 104857600 62914560 41943040 60% /"));
}

it('keeps the list and the actions bar as separate keyed blocks', function () {
    $component = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->assertSee('Select an environment to see what you can do with it.');

    foreach (['environment-selection', 'environments-grid', 'environments-table'] as $key) {
        $component->assertSeeHtml('wire:key="'.$key.'"');
    }

    $component->set('selectedEnvironmentUuid', $this->production->uuid)
        ->assertSee('Selected: '.$this->production->name)
        ->assertDontSee('Select an environment to see what you can do with it.')
        ->assertSeeHtml('wire:key="environments-table"');
});

it('closes the duplicate window when the selection changes', function () {
    serviceToClone($this->production, $this->server);

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->set('selectedEnvironmentUuid', $this->production->uuid)
        ->call('openCloneWizard')
        ->assertSet('showCloneWizard', true)
        ->set('selectedEnvironmentUuid', null)
        ->assertSet('showCloneWizard', false);
});

it('closes the duplicate window only when the press starts on the backdrop', function () {
    serviceToClone($this->production, $this->server);

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->set('selectedEnvironmentUuid', $this->production->uuid)
        ->call('openCloneWizard')
        ->assertSeeHtml('x-on:click.self="if (pressedBackdrop) $wire.closeCloneWizard()"')
        ->assertDontSeeHtml('<div wire:click="closeCloneWizard"');
});

it('offers to duplicate when staging is chosen and there is something to copy', function () {
    $question = 'Are you looking to duplicate an environment?';

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->set('environmentRole', Environment::ROLE_STAGING)
        ->assertDontSee($question);

    serviceToClone($this->production, $this->server);

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->set('environmentRole', Environment::ROLE_PRODUCTION)
        ->assertDontSee($question)
        ->set('environmentRole', Environment::ROLE_STAGING)
        ->assertSee($question);
});

it('tells how much space would be left after duplicating', function () {
    serviceToClone($this->production, $this->server);
    fakeServerSpace('10485760');

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->set('selectedEnvironmentUuid', $this->production->uuid)
        ->call('openCloneWizard')
        ->assertSee('Calculating the space it needs')
        ->call('loadCloneEstimate')
        ->assertSee('This environment uses 10 GB. After duplicating it, about 30 GB of 100 GB would be left on the server.')
        ->assertDontSee('Space is tight.');
});

it('warns when the copy would leave the server almost full', function () {
    serviceToClone($this->production, $this->server);
    fakeServerSpace('36700160');

    expect(app(CloneSpaceEstimate::class)->for($this->production))
        ->is_tight->toBeTrue()
        ->free_after->toBe(5 * 1024 ** 3);
});

it('says so when the space cannot be measured', function () {
    serviceToClone($this->production, $this->server);
    fakeServerSpace('');

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->set('selectedEnvironmentUuid', $this->production->uuid)
        ->call('openCloneWizard')
        ->call('loadCloneEstimate')
        ->assertSee('We could not calculate the space it needs.');
});

it('keeps showing why a copy failed after its environment was removed', function () {
    serviceToClone($this->production, $this->server);
    $key = 'odoo-clone-'.$this->project->id.'-'.$this->user->id;
    $component = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid]);

    Cache::put($key, ['step' => 3, 'done' => false, 'error' => 'That branch already exists on GitHub.', 'environment' => 'removed-environment'], 60);
    $component->call('refreshCloneProgress')->call('refreshCloneProgress');

    $failed = collect($component->get('environmentPayload'))->firstWhere('uuid', 'pending-clone');
    expect($failed['activity']['error'])->toBe('That branch already exists on GitHub.')
        ->and($failed['activity']['running'])->toBeFalse();
});
