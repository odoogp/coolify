<?php

use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooGit;
use App\Support\OdooJupyter;
use App\Support\ServiceOpenGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    Cache::flush();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0, 'fqdn' => 'https://getcloud.sh']));
    $this->team = Team::factory()->create();
    Process::fake();
    $key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'private_key_id' => $key->id]);
    $user = User::factory()->create();
    $this->team->members()->attach($user->id, ['role' => 'owner']);
    $this->actingAs($user);
    session(['currentTeam' => $this->team]);
    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
});

function odooIn(string $role, Project $project, Server $server): Service
{
    $environment = Environment::query()->create(['name' => 'env-'.$role, 'project_id' => $project->id, 'role' => $role]);
    $destination = $server->standaloneDockers()->first();
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'compose_parsing_version' => '5',
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:18\n  postgresql:\n    image: postgres:16-alpine\n",
    ]);
    ServiceApplication::create(['service_id' => $service->id, 'name' => 'odoo', 'image' => 'odoo:18', 'fqdn' => 'https://demo.example.test']);

    return $service->fresh();
}

it('neutralizes every staging when it starts and leaves production alone', function () {
    $staging = odooIn(Environment::ROLE_STAGING, $this->project, $this->server);
    $production = odooIn(Environment::ROLE_PRODUCTION, $this->project, $this->server);
    $staging->parse(isNew: true);
    $production->parse(isNew: true);

    $command = fn (Service $service): string => Yaml::parse($service->fresh()->docker_compose)['services']['odoo']['command'][0];

    expect($command($staging))->toContain('if [ "1" = 1 ]')
        ->and($command($production))->toContain('if [ "0" = 1 ]');
});

it('neutralizes with the client modules and before odoo opens', function () {
    $command = OdooJupyter::launchCommand('demo_staging', neutralize: true);
    $neutralize = strpos($command, 'odoo neutralize "$${db_args[@]}" --addons-path="$$addons_ok"');

    expect($neutralize)->not->toBeFalse()
        ->and($neutralize)->toBeGreaterThan(strpos($command, '-i base --stop-after-init'))
        ->and($neutralize)->toBeLessThan(strpos($command, 'exec setpriv'))
        ->and($command)->toContain('so Odoo stays closed');
});

it('does not open a staging while its data is being copied', function () {
    $service = odooIn(Environment::ROLE_STAGING, $this->project, $this->server);
    $service->environment_variables()->create(['key' => 'ODOO_LOGIN_SECRET', 'value' => 'secret', 'is_preview' => false]);
    $service->applications()->update(['status' => 'running']);
    $url = OdooGit::publicHttpsUrl($service);

    expect(OdooGit::canOpen($service->fresh()))->toBeTrue();
    OdooGit::markCopyingData($service, true);

    expect(OdooGit::canOpen($service->fresh()))->toBeFalse()
        ->and(ServiceOpenGate::mustWait($service, $url))->toBeTrue()
        ->and(ServiceOpenGate::waitingPage($service, $url))->toContain(__('We are copying the database and files.'));

    OdooGit::markCopyingData($service, false);
    expect(OdooGit::canOpen($service->fresh()))->toBeTrue();
});

it('copies the data before it waits for the certificate', function () {
    $job = file_get_contents(app_path('Jobs/CloneOdooStagingJob.php'));

    expect($job)->toContain('waitUntilOpen: false')
        ->and(strpos($job, 'OdooGit::copyProductionData'))->toBeLessThan(strpos($job, 'OdooGit::waitUntilOpen'));
});

it('stops a staging before a restore so its live data never runs, and never stops production', function () {
    $staging = odooIn(Environment::ROLE_STAGING, $this->project, $this->server);
    $production = odooIn(Environment::ROLE_PRODUCTION, $this->project, $this->server);

    expect(OdooGit::stopStagingBeforeRestore($production))->toBeFalse();
    Process::assertNothingRan();
    expect(OdooGit::stopStagingBeforeRestore($staging))->toBeTrue();
    Process::assertRan(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'odoo-'.$staging->uuid));
});
