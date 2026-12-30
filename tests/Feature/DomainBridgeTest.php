<?php

use App\Actions\Shared\CheckDomainDns;
use App\Jobs\SyncDomainBridgeJob;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\OdooProfile;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\Team;
use App\Support\DomainBridge;
use App\Support\OdooGit;
use App\Support\PlatformDomain;
use App\Support\PublicHttps;
use App\Support\ServiceOpenGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    Cache::flush();
    Queue::fake();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create([
        'id' => 0,
        'odoo_base_domain' => 'getcloud.sh',
        'fqdn' => 'https://getcloud.sh',
        'public_ipv4' => '159.69.56.112',
        'is_dns_validation_enabled' => true,
    ]));
    seedOdooComposeVersions();
    $root = Team::query()->find(0) ?? Team::factory()->create(['id' => 0]);
    $key = PrivateKey::factory()->create(['team_id' => $root->id]);
    $this->main = Server::factory()->create(['id' => 0, 'team_id' => $root->id, 'ip' => 'host.docker.internal', 'private_key_id' => $key->id]);
    $this->main->proxy->set('type', 'NONE');
    $this->main->proxy->set('external_proxy_name', 'easypanel-traefik');
    $this->main->save();
    $this->main->settings->update(['is_reachable' => true, 'is_usable' => true]);

    $this->team = Team::factory()->create();
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'ip' => '204.168.231.172']);
    $this->project = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'HP20']);
    $this->project->enableOdoo('20');
    OdooProfile::query()->where('project_id', $this->project->id)->update(['subdomain' => 'hp20']);
    $this->staging = Environment::query()->create(['name' => 'staging-1', 'project_id' => $this->project->id, 'role' => Environment::ROLE_STAGING]);
    $this->host = OdooGit::hostFor($this->project->fresh(), $this->staging);
    PlatformDomain::resolveUsing(fn (string $host): array => ['159.69.56.112']);
});

afterEach(fn () => PlatformDomain::resolveUsing(null));

function bridgedOdoo(Environment $environment, Server $server, string $host): Service
{
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create(['service_id' => $service->id, 'name' => 'odoo', 'image' => 'odoo:20', 'fqdn' => 'https://'.$host]);

    return $service->fresh();
}

function bridgeStatus(string $status): void
{
    test()->mock(PublicHttps::class)->shouldReceive('status')->andReturn($status);
}

it('serves a staging that lives on another server through the main one', function () {
    Process::fake(['*' => Process::result('')]);
    bridgeStatus(PublicHttps::PENDING);
    $service = bridgedOdoo($this->staging, $this->server, $this->host);

    expect($this->host)->toBe('hp20-staging-1-'.$this->staging->id.'.getcloud.sh')
        ->and(DomainBridge::hostFor($service))->toBe($this->host)
        ->and(DomainBridge::sync($service))->toBeTrue();

    Process::assertRan(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'docker run -d --name getcloud-bridge-'.$service->uuid));

    $commands = implode("\n", DomainBridge::startCommands('getcloud-bridge-x', $this->host, '204.168.231.172', 'abc', $this->main->fresh()));
    expect($commands)->toContain('rule=Host(`'.$this->host.'`)')
        ->toContain('entrypoints=https')
        ->toContain('tls.certresolver=letsencrypt')
        ->toContain("--to 'https://204.168.231.172' --insecure")
        ->toContain('coolify.managed=true')
        ->toContain('easypanel-traefik');
});

it('does not touch an address that already works by other means', function () {
    Process::fake(['*' => Process::result('')]);
    bridgeStatus(PublicHttps::READY);

    expect(DomainBridge::sync(bridgedOdoo($this->staging, $this->server, $this->host)))->toBeFalse();
    Process::assertDidntRun(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'docker run -d'));
});

it('needs no bridge when the address leads to its own server or odoo is on the main one', function () {
    $service = bridgedOdoo($this->staging, $this->server, $this->host);
    PlatformDomain::resolveUsing(fn (string $host): array => ['204.168.231.172']);
    expect(DomainBridge::hostFor($service))->toBeNull();

    Cache::flush();
    PlatformDomain::resolveUsing(fn (string $host): array => ['159.69.56.112']);
    expect(DomainBridge::hostFor($service->fresh()))->toBe($this->host);
    $service->forceFill(['server_id' => 0])->save();
    expect(DomainBridge::hostFor($service->fresh()))->toBeNull();
});

it('never takes the address of the panel, of someone else or outside the platform', function () {
    $service = bridgedOdoo($this->staging, $this->server, $this->host);
    foreach (['getcloud.sh', 'panel.getcloud.sh', 'otro-cliente.getcloud.sh', 'a.b.getcloud.sh', 'tienda.example.com'] as $host) {
        $service->applications()->update(['fqdn' => 'https://'.$host]);
        expect(DomainBridge::hostFor($service->fresh()))->toBeNull();
    }

    $service->applications()->update(['fqdn' => 'https://'.$this->host]);
    expect(DomainBridge::hostFor($service->fresh()))->toBe($this->host);
    $other = Project::factory()->create(['team_id' => Team::factory()->create()->id])->environments()->first();
    expect(fn () => bridgedOdoo($other, $this->server, $this->host))->toThrow(RuntimeException::class);
    bridgedOdoo($other, $this->server, 'otra-tienda.getcloud.sh');
    // Rows saved before that guard existed.
    ServiceApplication::query()->latest('id')->first()->updateQuietly(['fqdn' => 'https://'.$this->host]);
    expect(DomainBridge::hostFor($service->fresh()))->toBeNull();
});

it('refuses a server with a private address', function (string $ip) {
    $service = bridgedOdoo($this->staging, $this->server, $this->host);
    $this->server->forceFill(['ip' => $ip])->save();

    expect(DomainBridge::hostFor($service->fresh()))->toBeNull();
})->with(['10.0.0.5', '172.17.0.1', '127.0.0.1', '169.254.169.254']);

it('repairs the address once a minute while someone waits and does not ask for a DNS record', function () {
    InstanceSettings::query()->find(0)->update(['custom_dns_servers' => '']);
    bridgeStatus(PublicHttps::PENDING);
    $service = bridgedOdoo($this->staging, $this->server, $this->host);
    $url = 'https://'.$this->host;

    expect(ServiceOpenGate::mustWait($service, $url))->toBeTrue();
    ServiceOpenGate::mustWait($service, $url);
    Queue::assertPushed(SyncDomainBridgeJob::class, 1);
    expect(ServiceOpenGate::waitingPage($service, $url))->toContain(e(__('We are preparing the secure address of your site.')))
        ->and(CheckDomainDns::run([$url => $url], $this->server, '204.168.231.172')[$url]['status'])->toBe('ok');
});

it('removes the bridge from the main server with the service', function () {
    Process::fake(['*' => Process::result('')]);
    $service = bridgedOdoo($this->staging, $this->server, $this->host);
    DomainBridge::remove($service);

    Process::assertRan(fn ($process): bool => str_contains(is_array($process->command) ? implode(' ', $process->command) : $process->command, 'docker rm -f getcloud-bridge-'.$service->uuid));
});
