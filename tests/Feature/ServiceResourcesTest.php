<?php

use App\Http\Controllers\ServiceResourcesController;
use App\Jobs\UpgradeOdooMonitorJob;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooMonitor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));

    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->environment = $this->project->environments()->first()
        ?? $this->project->environments()->create(['name' => 'production']);
    $this->service = Service::factory()->create([
        'environment_id' => $this->environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create([
        'service_id' => $this->service->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://odoogp.getcloud.sh',
    ]);
    $this->monitor = ServiceApplication::create([
        'service_id' => $this->service->id,
        'name' => 'monitor',
        'human_name' => 'Monitor',
        'image' => 'python:3.12-alpine',
        'fqdn' => 'https://monitor-'.$this->service->uuid.'.159.69.56.112.sslip.io',
    ]);
});

it('serves resources under the odoo domain instead of an address with the server ip', function () {
    expect(OdooMonitor::alignRoute($this->service))->toBeTrue();

    $monitor = $this->monitor->fresh();

    expect($monitor->fqdn)->toBe('https://odoogp.getcloud.sh/_recursos')
        ->and($monitor->fqdn)->not->toContain('sslip')
        ->and((string) $monitor->ports)->toBe('8090')
        ->and($monitor->is_stripprefix_enabled)->toBeTruthy()
        ->and($monitor->is_gzip_enabled)->toBeFalsy()
        ->and(OdooMonitor::alignRoute($this->service->fresh()))->toBeFalse();
});

it('routes only /_recursos of the odoo host to the resources container', function () {
    $labels = fqdnLabelsForTraefik(
        uuid: 'abc123',
        domains: collect(['https://odoogp.getcloud.sh/_recursos']),
        is_force_https_enabled: true,
        onlyPort: '8090',
        is_gzip_enabled: false,
        is_stripprefix_enabled: true,
        service_name: 'monitor',
    )->implode("\n");

    expect($labels)->toContain('Host(`odoogp.getcloud.sh`) && PathPrefix(`/_recursos`)')
        ->and($labels)->toContain('stripprefix.prefixes=/_recursos')
        ->and($labels)->toContain('loadbalancer.server.port=8090')
        ->and($labels)->not->toContain('sslip');
});

it('opens resources with a two-minute signed ticket', function () {
    $this->service->environment_variables()->create([
        'key' => 'SERVICE_PASSWORD_MONITOR',
        'value' => 'monitor-secret',
        'is_preview' => false,
    ]);

    $url = OdooMonitor::openUrl($this->service->fresh(), 1700000000);

    expect($url)->toBe('https://odoogp.getcloud.sh/_recursos/?t='.OdooMonitor::ticket('monitor-secret', 1700000120));
});

it('does not open resources without the monitor secret or a domain', function () {
    expect(OdooMonitor::openUrl($this->service))->toBeNull();

    $this->service->environment_variables()->create([
        'key' => 'SERVICE_PASSWORD_MONITOR',
        'value' => 'monitor-secret',
        'is_preview' => false,
    ]);
    $this->service->applications()->where('name', 'odoo')->update(['fqdn' => null]);

    expect(OdooMonitor::openUrl($this->service->fresh()))->toBeNull();
});

it('links the panel to the getcloud route, which redirects with a fresh ticket', function () {
    $this->service->environment_variables()->create([
        'key' => 'SERVICE_PASSWORD_MONITOR',
        'value' => 'monitor-secret',
        'is_preview' => false,
    ]);

    $link = OdooMonitor::urlFor($this->service);
    expect($link)->toBe(route('project.service.resources', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ]));

    // Called directly: HTTP test requests hit the Redis-backed maintenance check.
    $response = app(ServiceResourcesController::class)($this->project->uuid, $this->environment->uuid, $this->service->uuid);

    expect($response->getTargetUrl())->toStartWith('https://odoogp.getcloud.sh/_recursos/?t=open.');
});

it('queues the monitor swap after an update only for running odoo still on beszel', function () {
    Queue::fake();
    $beszel = Yaml::dump(['services' => [
        'odoo' => ['image' => 'odoo:20'],
        'monitor' => ['image' => 'python:3.12-alpine', 'command' => ['import beszel']],
    ]], 8, 2);
    $this->service->forceFill(['docker_compose' => $beszel])->save();
    $this->service->applications()->update(['status' => 'running:healthy']);

    $stopped = Service::factory()->create([
        'environment_id' => $this->environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
        'docker_compose' => $beszel,
    ]);
    ServiceApplication::create([
        'service_id' => $stopped->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
        'status' => 'exited',
    ]);

    expect(UpgradeOdooMonitorJob::dispatchForOutdated())->toBe(1);

    Queue::assertPushed(UpgradeOdooMonitorJob::class, fn (UpgradeOdooMonitorJob $job): bool => $job->serviceId === $this->service->id);
    Queue::assertNotPushed(UpgradeOdooMonitorJob::class, fn (UpgradeOdooMonitorJob $job): bool => $job->serviceId === $stopped->id);
});

it('leaves a monitor that already runs the current resources build alone', function () {
    $current = Yaml::dump(['services' => [
        'odoo' => ['image' => 'odoo:20'],
        'monitor' => ['image' => 'python:3.12-alpine', 'command' => [OdooMonitor::script()]],
    ]], 8, 2);
    $this->service->forceFill(['docker_compose' => $current])->save();

    $other = new Service;
    $other->docker_compose_raw = "services:\n  wordpress:\n    image: wordpress\n";
    $other->docker_compose = "services:\n  monitor:\n    command: ['x']\n";

    expect(UpgradeOdooMonitorJob::needsUpgrade($this->service->fresh()))->toBeFalse()
        ->and(UpgradeOdooMonitorJob::needsUpgrade($other))->toBeFalse();
});

it('recreates only the monitor container, never odoo', function () {
    $command = UpgradeOdooMonitorJob::recreateCommand($this->service);

    expect($command)->toContain('--project-name '.$this->service->uuid)
        ->and($command)->toEndWith('up -d --no-deps --force-recreate monitor')
        ->and($command)->not->toContain('--remove-orphans');
});
