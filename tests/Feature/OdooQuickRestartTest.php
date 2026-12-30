<?php

use App\Livewire\Project\Service\Heading;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    Process::fake();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    $this->team = Team::factory()->create();
    $user = User::factory()->create();
    $this->team->members()->attach($user->id, ['role' => 'owner']);
    $this->actingAs($user);
    session(['currentTeam' => $this->team]);
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    $server->settings->update(['is_reachable' => true, 'is_usable' => true]);
    $destination = $server->standaloneDockers()->first();
    $this->service = Service::factory()->create([
        'environment_id' => Project::factory()->create(['team_id' => $this->team->id])->productionEnvironment()->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:18\n",
    ]);
    ServiceApplication::create(['service_id' => $this->service->id, 'name' => 'odoo', 'image' => 'odoo:18', 'status' => 'running']);
});

function ranCommands(): string
{
    $commands = [];
    Process::assertRan(function ($process) use (&$commands): bool {
        $commands[] = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        return true;
    });

    return implode("\n", $commands);
}

it('restarts only odoo, without recreating anything or downloading images', function () {
    $this->service->isConfigurationChanged(true);

    $heading = new Heading;
    $heading->service = $this->service->fresh();
    $heading->quickRestart();

    expect(ranCommands())->toContain('docker restart')
        ->toContain('odoo-'.$this->service->uuid)
        ->not->toContain('docker compose')
        ->not->toContain('docker rm')
        ->not->toContain('pull');
});

it('only downloads a new version when it is asked for', function () {
    $source = file_get_contents(app_path('Livewire/Project/Service/Heading.php'));
    $start = str($source)->after('public function start()')->before('public function forceDeploy()')->toString();
    $restart = str($source)->after('public function restart()')->before('public function pullAndRestartEvent()')->toString();

    expect($start)->not->toContain('pullLatestImages')
        ->and($restart)->not->toContain('pullLatestImages')
        ->and(file_get_contents(app_path('Livewire/Dashboard.php')))->not->toContain('pullLatestImages: true');
});

it('offers the quick restart on odoo and warns about changes it does not apply', function () {
    $this->service->isConfigurationChanged(true);
    $heading = Livewire::test(Heading::class, ['service' => $this->service->fresh(), 'parameters' => [], 'query' => []])
        ->assertSee('Quick restart')
        ->assertSee('Apply changes and restart')
        ->call('quickRestart')
        ->assertDispatched('success');

    $this->service->environment_variables()->create(['key' => 'NEW_SETTING', 'value' => 'x', 'is_preview' => false]);
    $heading->call('quickRestart')->assertDispatched('info');
});
