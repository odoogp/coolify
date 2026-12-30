<?php

use App\Models\Environment;
use App\Models\GpshNotice;
use App\Models\InstanceSettings;
use App\Models\OdooProfile;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\Team;
use App\Support\OdooGit;
use App\Support\OdooJupyter;
use App\Support\PlatformDomain;
use App\Support\ServiceOpenGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    Cache::flush();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create([
        'id' => 0,
        'odoo_base_domain' => 'getcloud.sh',
        'fqdn' => 'https://getcloud.sh',
    ]));
    seedOdooComposeVersions();
    $this->team = Team::factory()->create();
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'ip' => '203.0.113.10']);
    $this->project = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'HP20']);
    $this->project->enableOdoo('20');
    OdooProfile::query()->where('project_id', $this->project->id)->update(['subdomain' => 'hp20']);
    $this->staging = Environment::query()->create([
        'name' => 'staging-1',
        'project_id' => $this->project->id,
        'role' => Environment::ROLE_STAGING,
    ]);
});

afterEach(fn () => PlatformDomain::resolveUsing(null));

function oneTimeOdoo(Environment $environment, Server $server, string $fqdn): Service
{
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create(['service_id' => $service->id, 'name' => 'odoo', 'image' => 'odoo:20', 'fqdn' => $fqdn]);

    return $service->fresh();
}

function loginQuery(string $url): array
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

it('opens odoo with a different signed link each time and never sends the secret', function () {
    $service = oneTimeOdoo($this->staging, $this->server, 'https://hp20.example.test');
    OdooGit::ensureLoginSecret($service);
    $service = $service->fresh();

    $first = loginQuery(OdooGit::enterUrl($service, 'demo'));
    $second = loginQuery(OdooGit::enterUrl($service, 'demo'));
    $message = implode('|', ['connect', 'demo', $first['expires'], $first['nonce']]);

    expect(array_keys($first))->toBe(['expires', 'nonce', 'signature', 'login'])
        ->and((int) $first['expires'] - time())->toBeLessThanOrEqual(60)
        ->and($first['nonce'])->not->toBe($second['nonce'])
        ->and($first['signature'])->toBe(hash_hmac('sha256', $message, OdooGit::loginKey($service)))
        ->and(OdooGit::enterUrl($service))->not->toContain(OdooGit::runtimeValue($service, 'ODOO_LOGIN_SECRET'));
});

it('keeps a running odoo on its old token until the next start replaces it', function () {
    $service = oneTimeOdoo($this->staging, $this->server, 'https://hp20.example.test');
    $service->environment_variables()->create(['key' => 'ODOO_LOGIN_TOKEN', 'value' => 'oldtoken', 'is_preview' => false]);

    OdooGit::prepareInstance($service);
    expect(OdooGit::enterUrl($service->fresh()))->toEndWith('?token=oldtoken');

    OdooGit::ensureLoginSecret($service);
    OdooGit::prepareInstance($service);
    $secret = OdooGit::runtimeValue($service, 'ODOO_LOGIN_SECRET');
    OdooGit::ensureLoginSecret($service);

    expect(OdooGit::enterUrl($service->fresh()))->not->toContain('token=')
        ->and(OdooGit::runtimeValue($service, 'ODOO_LOGIN_TOKEN'))->toBe('')
        ->and(OdooGit::runtimeValue($service, 'ODOO_LOGIN_SECRET'))->toBe($secret);
});

it('gives two services with the same copied secret different keys', function () {
    $one = oneTimeOdoo($this->staging, $this->server, 'https://one.example.test');
    $two = oneTimeOdoo($this->staging, $this->server, 'https://two.example.test');
    foreach ([$one, $two] as $service) {
        $service->environment_variables()->create(['key' => 'ODOO_LOGIN_SECRET', 'value' => 'samesecret', 'is_preview' => false]);
    }

    expect(OdooGit::loginKey($one))->not->toBe(OdooGit::loginKey($two));
});

it('sends notices through the panel instead of storing a login link', function () {
    $service = oneTimeOdoo($this->staging, $this->server, 'https://hp20.example.test');
    OdooGit::ensureLoginSecret($service);
    $notice = (new GpshNotice)->forceFill(['kind' => 'accessible', 'service_id' => $service->id]);

    expect($notice->href())->toEndWith('/service/'.$service->uuid.'/enter')
        ->and($notice->actionLabel())->toBe(__('Open Odoo'));
});

it('waits for the certificate only when the address reaches the server', function () {
    $service = oneTimeOdoo($this->staging, $this->server, 'https://hp20-staging-1-30.getcloud.sh');

    PlatformDomain::resolveUsing(fn (string $host): array => ['203.0.113.10']);
    expect(OdooGit::openReadyCommand($service))->toContain('grep -qi encrypt')
        ->and(ServiceOpenGate::waitingPage($service, 'https://hp20-staging-1-30.getcloud.sh'))->not->toContain(__('The address of your site does not point to its server yet.'));

    Cache::flush();
    PlatformDomain::resolveUsing(fn (string $host): array => ['198.51.100.7']);
    expect(OdooGit::openReadyCommand($service))->not->toContain('grep -qi encrypt')
        ->toContain('/web/login')
        ->and(ServiceOpenGate::waitingPage($service, 'https://hp20-staging-1-30.getcloud.sh'))->toContain(__('The address of your site does not point to its server yet.'));
});

it('lets jupyter have its own certificate when the odoo address does not reach the server', function () {
    $services = [
        'odoo' => ['image' => 'odoo:20', 'labels' => [
            'traefik.http.routers.https-0-abc.tls.domains[0].main=hp20-staging-1-30.getcloud.sh',
            'traefik.http.routers.https-0-abc.tls.certresolver=letsencrypt',
        ]],
        'jupyter' => ['image' => 'jupyter', 'labels' => [
            'traefik.http.routers.https-0-abc-jupyter.tls.domains[0].main=jupyter-abc.sslip.io',
            'traefik.http.routers.https-0-abc-jupyter.tls.certresolver=letsencrypt',
        ]],
    ];

    $shared = OdooJupyter::alignParsedServices($services, 'hp20', sharedCertificate: true);
    $own = OdooJupyter::alignParsedServices($services, 'hp20', sharedCertificate: false);

    expect(implode("\n", $shared['jupyter']['labels']))->not->toContain('certresolver')
        ->and(implode("\n", $own['jupyter']['labels']))->toContain('certresolver=letsencrypt')
        ->and(implode("\n", $own['odoo']['labels']))->not->toContain('.sans=');
});

it('puts new staging on the wildcard domain of its server and never moves an existing address', function () {
    $this->server->settings->update(['wildcard_domain' => 'https://hp.getcloud.sh']);
    $production = $this->project->productionEnvironment();
    oneTimeOdoo($production, $this->server, 'https://hp20.getcloud.sh');
    $service = oneTimeOdoo($this->staging, $this->server, 'https://odoo-abc.hp.getcloud.sh');
    $label = 'hp20-staging-1-'.$this->staging->id;

    expect(OdooGit::hostFor($this->project->fresh(), $production))->toBe('hp20.getcloud.sh')
        ->and(OdooGit::hostFor($this->project->fresh(), $this->staging))->toBe($label.'.hp.getcloud.sh');

    OdooGit::useHttps($service);
    expect(OdooGit::publicHttpsUrl($service->fresh()))->toBe('https://'.$label.'.hp.getcloud.sh')
        ->and(OdooGit::useHttps($service->fresh()))->toBeFalse();

    $service->applications()->first()->update(['fqdn' => 'https://'.$label.'.getcloud.sh']);
    expect(OdooGit::hostFor($this->project->fresh(), $this->staging))->toBe($label.'.getcloud.sh');
});
