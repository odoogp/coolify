<?php

use App\Livewire\Project\Shared\ConfigurationChecker;
use App\Models\Environment;
use App\Models\EnvironmentVariable;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::updateOrCreate(['id' => 0], ['id' => 0]));

    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $server = Server::factory()->create(['team_id' => $this->team->id]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::firstOrCreate(
        ['server_id' => $server->id, 'network' => 'coolify'],
        ['uuid' => (string) Str::uuid(), 'name' => 'test-docker'],
    ));
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $environment = Environment::factory()->create(['project_id' => $project->id]);

    $this->service = Service::factory()->create([
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $this->odoo = ServiceApplication::create([
        'uuid' => (string) Str::uuid(),
        'service_id' => $this->service->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://gea.example.com',
    ]);
    $this->secret = EnvironmentVariable::create([
        'key' => 'ODOO_ADMIN_PASSWORD',
        'value' => 'first-secret',
        'resourceable_type' => Service::class,
        'resourceable_id' => $this->service->id,
    ]);
});

it('says a service that was never deployed has not been deployed instead of listing changes', function () {
    expect($this->service->fresh()->pendingConfigurationChanges())->toBe([
        'never_deployed' => true,
        'changes' => [],
    ]);
});

it('lists what changed since the last deploy without exposing secret values', function () {
    $this->service->fresh()->isConfigurationChanged(save: true);

    $this->odoo->update(['fqdn' => 'https://gea2.example.com', 'image' => 'odoo:20.1']);
    $this->secret->update(['value' => 'second-secret']);
    EnvironmentVariable::create([
        'key' => 'ODOO_WORKERS',
        'value' => '4',
        'resourceable_type' => Service::class,
        'resourceable_id' => $this->service->id,
    ]);

    $pending = $this->service->fresh()->pendingConfigurationChanges();

    expect($pending['never_deployed'])->toBeFalse()
        ->and($pending['changes'])->toContain(
            'Domain of Odoo: https://gea.example.com → https://gea2.example.com',
            'Image of Odoo: odoo:20 → odoo:20.1',
            'Environment variable changed: ODOO_ADMIN_PASSWORD',
            'Environment variable added: ODOO_WORKERS',
        )
        ->and(json_encode($pending))->not->toContain('second-secret')->not->toContain('first-secret');
});

it('has no pending changes right after a deploy', function () {
    $service = $this->service->fresh();
    $service->isConfigurationChanged(save: true);

    expect($service->fresh()->isConfigurationChanged())->toBeFalse()
        ->and($service->fresh()->pendingConfigurationChanges()['changes'])->toBe([]);
});

it('shows the pending service changes in the warning', function () {
    $this->service->fresh()->isConfigurationChanged(save: true);
    $this->odoo->update(['fqdn' => 'https://gea2.example.com', 'status' => 'running:healthy']);

    Livewire::test(ConfigurationChecker::class, ['resource' => $this->service->fresh()])
        ->assertSet('isConfigurationChanged', true)
        ->assertSet('configurationDiff.changes', ['Domain of Odoo: https://gea.example.com → https://gea2.example.com'])
        ->assertSee('Domain of Odoo: https://gea.example.com → https://gea2.example.com');
});
