<?php

use App\Http\Controllers\ServiceResourcesController;
use App\Jobs\UpgradeOdooMonitorJob;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooMonitor;
use App\Support\RemoteCommandRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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
    $key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'private_key_id' => $key->id, 'user' => 'ubuntu']);
    $this->service = Service::factory()->create([
        'environment_id' => $this->environment->id,
        'server_id' => $this->server->id,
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

it('takes the monitor off any public address, sslip or odoo domain', function () {
    expect(OdooMonitor::detachRoute($this->service))->toBeTrue()
        ->and($this->monitor->fresh()->fqdn)->toBeNull()
        ->and(OdooMonitor::detachRoute($this->service->fresh()))->toBeFalse();
});

it('reads the report from inside the monitor container for known ranges only', function () {
    $command = OdooMonitor::reportCommand($this->service, '7d');

    expect($command)->toStartWith('docker exec monitor-'.$this->service->uuid.' python -c ')
        ->and($command)->toContain('http://127.0.0.1:8090/api/data?range=7d')
        ->and(OdooMonitor::reportCommand($this->service, '1h; rm -rf /'))->toBeNull()
        ->and(parseCommandsByLineForSudo(collect([$command]), $this->server))
        ->toBe(['sudo '.$command]);
});

it('opens resources at the getcloud address, without the odoo domain or the server ip', function () {
    $parameters = [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ];
    expect(OdooMonitor::urlFor($this->service))->toBe(route('project.service.resources', $parameters));

    // Called directly: HTTP test requests hit the Redis-backed maintenance check.
    $html = (string) app(ServiceResourcesController::class)
        ->show($this->project->uuid, $this->environment->uuid, $this->service->uuid)
        ->getContent();

    expect($html)->toContain('Recursos · ')
        ->and($html)->toContain('var DATA_URL = "'.route('project.service.resources.data', $parameters).'"')
        ->and($html)->not->toContain('odoogp.getcloud.sh')
        ->and($html)->not->toContain('sslip')
        ->and($html)->not->toContain('__DATA_URL__');
});

it('serves the monitor report through getcloud and reports a monitor that is still starting', function () {
    $runner = new class extends RemoteCommandRunner
    {
        public array $commands = [];

        public string $output = '{"range":"1h","times":[1],"containers":[{"name":"odoo"}],"volumes":[]}';

        public function run(array $commands, Server $server): string
        {
            $this->commands = array_merge($this->commands, $commands);
            if ($this->output === 'fail') {
                throw new RuntimeException('no container');
            }

            return $this->output;
        }
    };
    app()->instance(RemoteCommandRunner::class, $runner);
    $controller = app(ServiceResourcesController::class);

    $response = $controller->data(Request::create('/', 'GET', ['range' => '1h']), $this->project->uuid, $this->environment->uuid, $this->service->uuid);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true)['containers'][0]['name'])->toBe('odoo')
        ->and($runner->commands[0])->toContain('monitor-'.$this->service->uuid);

    $runner->output = 'fail';
    $failed = $controller->data(Request::create('/', 'GET', ['range' => '24h']), $this->project->uuid, $this->environment->uuid, $this->service->uuid);

    expect($failed->getStatusCode())->toBe(503);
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

it('ships the resources program and page in the production image', function () {
    $dockerfile = (string) file_get_contents(base_path('docker/production/Dockerfile'));

    expect($dockerfile)->toContain('COPY --chown=www-data:www-data resources/getcloud-monitor ./resources/getcloud-monitor')
        ->and(OdooMonitor::script())->not->toBe('')
        ->and(OdooMonitor::page('x', '/data', '/back'))->not->toBeNull();
});
