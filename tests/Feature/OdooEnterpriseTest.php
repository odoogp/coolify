<?php

use App\Actions\Service\StartService;
use App\Livewire\Project\Service\OdooEnterprise as ServiceEnterprise;
use App\Livewire\Settings\OdooEnterprise as EnterpriseSettings;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\OdooEnterpriseRelease;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooEnterprise;
use App\Support\OdooJupyter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function enterpriseRelease(string $version = '20', string $character = 'a'): OdooEnterpriseRelease
{
    return OdooEnterpriseRelease::query()->create([
        'repository' => 'acme/enterprise',
        'version' => $version,
        'commit_sha' => str_repeat($character, 40),
        'commit_message' => 'December fixes',
    ]);
}

beforeEach(function () {
    Process::fake(['*' => Process::result(output: '')]);
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    $this->rootTeam = Team::factory()->make(['name' => 'Root']);
    $this->rootTeam->id = 0;
    $this->rootTeam->save();
    $this->owner = User::factory()->create();
    $this->owner->teams()->attach(0, ['role' => 'owner']);

    $this->team = Team::factory()->create();
    $this->client = User::factory()->create();
    $this->client->teams()->attach($this->team, ['role' => 'owner']);
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->environment = $project->environments()->first();
    $key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $server = Server::factory()->create(['team_id' => $this->team->id, 'private_key_id' => $key->id]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();
    $this->service = Service::factory()->create([
        'environment_id' => $this->environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n    volumes:\n      - odoo-extra-addons:/mnt/extra-addons\n",
    ]);

    $this->actingAs($this->owner->fresh());
    session(['currentTeam' => $this->rootTeam]);
});

it('keeps an environment on its release when a newer one appears', function () {
    $first = enterpriseRelease();
    OdooEnterprise::pin($this->service, $first);
    enterpriseRelease(character: 'b');

    expect(OdooEnterprise::releaseFor($this->service->fresh())->id)->toBe($first->id)
        ->and(OdooEnterprise::mountFor($this->service->fresh()))
        ->toBe('/data/coolify/odoo-enterprise/20.0/'.str_repeat('a', 40).':/mnt/odoo-enterprise:ro');

    OdooEnterprise::pin($this->service, null);
    expect(OdooEnterprise::mountFor($this->service->fresh()))->toBeNull();
});

it('refuses a release of another odoo version', function () {
    expect(fn () => OdooEnterprise::pin($this->service, enterpriseRelease('19')))->toThrow(InvalidArgumentException::class);
});

it('refuses to start when the odoo image no longer matches the pinned release', function () {
    Process::fake();
    OdooEnterprise::pin($this->service, enterpriseRelease());
    $this->service->update(['docker_compose_raw' => str_replace('odoo:20', 'odoo:19', $this->service->docker_compose_raw)]);

    expect(fn () => OdooEnterprise::ensureInstalledFor($this->service->fresh()))->toThrow(InvalidArgumentException::class);
    Process::assertNothingRan();
});

it('starts without github when the release is already on the server', function () {
    Http::fake();
    Process::fake(['*' => Process::result(output: str_repeat('a', 40))]);
    OdooEnterprise::pin($this->service, enterpriseRelease());

    OdooEnterprise::ensureInstalledFor($this->service->fresh());

    Http::assertNothingSent();
    Process::assertDidntRun(fn ($process): bool => str_contains((string) $process->command, 'docker run'));
});

it('mounts enterprise in odoo only, never in jupyter', function () {
    $services = [
        'odoo' => ['image' => 'odoo:20', 'volumes' => ['x_odoo-extra-addons:/mnt/extra-addons']],
        'jupyter' => ['image' => 'jupyter/datascience-notebook:latest', 'volumes' => []],
    ];
    $mount = OdooEnterprise::hostPath(enterpriseRelease()).':'.OdooEnterprise::MOUNT.':ro';

    $with = OdooJupyter::alignParsedServices($services, 'acme', enterpriseMount: $mount);
    $without = OdooJupyter::alignParsedServices($services, 'acme');

    expect($with['odoo']['volumes'])->toContain($mount)
        ->and($with['jupyter']['volumes'])->toBe(['x_odoo-extra-addons:/workspace/addons'])
        ->and($with['odoo']['command'][0])->toContain('/mnt/odoo-enterprise/web_enterprise')
        ->and(implode(' ', $without['odoo']['volumes']))->not->toContain('odoo-enterprise');
});

it('writes the pinned release into the parsed compose', function () {
    OdooEnterprise::pin($this->service, enterpriseRelease());
    $service = $this->service->fresh();
    $service->parse();

    expect($service->fresh()->docker_compose)->toContain('/data/coolify/odoo-enterprise/20.0/'.str_repeat('a', 40))
        ->and($service->fresh()->docker_compose_raw)->not->toContain('odoo-enterprise');
});

it('installs a release atomically without leaking the token into the checkout', function () {
    $commands = OdooEnterprise::installCommands(enterpriseRelease(), 'https://x-access-token:secret@github.com/acme/enterprise.git');
    $script = $commands[1];

    expect($commands[0])->toBe('mkdir -p /data/coolify/odoo-enterprise/20.0')
        ->and($script)->toContain('OEEL-1')
        ->and($script)->not->toContain('x-access-token:secret')
        ->and(strpos($script, '.complete', strpos($script, 'chmod')))->toBeLessThan(strrpos($script, 'mv /releases'));
});

it('leaves the install script intact for non-root servers', function () {
    $server = $this->service->destination->server;
    $server->forceFill(['user' => 'ubuntu'])->save();
    $commands = OdooEnterprise::installCommands(enterpriseRelease(), 'https://github.com/acme/enterprise.git');
    $parsed = parseCommandsByLineForSudo(collect($commands), $server);

    expect($parsed[1])->toBe('sudo '.$commands[1]);
});

it('registers the head commit of the version branch once', function () {
    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $rsaKey);
    $githubApp = GithubApp::create([
        'name' => 'House', 'api_url' => 'https://api.github.com', 'html_url' => 'https://github.com',
        'app_id' => 1, 'installation_id' => 2, 'team_id' => 0, 'is_public' => false,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => 0, 'private_key' => $rsaKey])->id,
    ]);
    instanceSettings()->update(['odoo_enterprise_repository' => 'acme/enterprise', 'odoo_owner_github_app_id' => $githubApp->id]);
    Http::fake([
        '*/access_tokens' => Http::response(['token' => 'secret'], 201),
        '*/repos/acme/enterprise/commits/20.0' => Http::response([
            'sha' => str_repeat('c', 40),
            'commit' => ['message' => "Fix\n\nbody", 'committer' => ['date' => '2026-12-20T10:00:00Z']],
        ]),
        '*' => Http::response('', 200, ['Date' => now()->toRfc7231String()]),
    ]);

    Livewire::test(EnterpriseSettings::class)->set('version', '20')->call('sync')->assertDispatched('success');
    Livewire::test(EnterpriseSettings::class)->set('version', '20')->call('sync')->assertDispatched('success');

    expect(OdooEnterpriseRelease::query()->count())->toBe(1)
        ->and(OdooEnterpriseRelease::query()->first()->commit_message)->toBe('Fix');
});

it('lets the owner enable enterprise from the service', function () {
    Queue::fake();
    $this->owner->teams()->attach($this->team, ['role' => 'admin']);
    $this->actingAs($this->owner->fresh());
    $release = enterpriseRelease();

    Livewire::test(ServiceEnterprise::class, ['service' => $this->service])
        ->assertSet('enabled', false)
        ->set('enabled', true)
        ->set('releaseId', $release->id)
        ->call('apply')
        ->assertDispatched('success');

    expect($this->environment->fresh()->odooBranch->odoo_enterprise_release_id)->toBe($release->id);
});

it('forbids clients from both screens', function () {
    $this->actingAs($this->client->fresh());
    session(['currentTeam' => $this->team]);

    Livewire::test(EnterpriseSettings::class)->assertForbidden();
    Livewire::test(ServiceEnterprise::class, ['service' => $this->service])->assertForbidden();
});

it('checks the release before touching running containers', function () {
    $start = file_get_contents((new ReflectionClass(StartService::class))->getFileName());

    expect(strpos($start, 'OdooEnterprise::ensureInstalledFor'))->toBeLessThan(strpos($start, 'StopService::run'));
});
