<?php

use App\Http\Controllers\ServiceOpenController;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooGit;
use App\Support\OdooOfflinePage;
use App\Support\PlatformDomain;
use App\Support\PublicHttps;
use App\Support\ServiceOpenGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

const PLATFORM_WORDPRESS = <<<'YAML'
services:
  wordpress:
    image: wordpress:latest
    environment:
      - SERVICE_URL_WORDPRESS
      - SITE=${SERVICE_FQDN_WORDPRESS}
  mariadb:
    image: mariadb:11
YAML;

beforeEach(function () {
    config(['cache.default' => 'array']);
    Cache::flush();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create([
        'id' => 0,
        'odoo_base_domain' => 'getcloud.sh',
        'fqdn' => 'https://getcloud.sh',
    ]));
    $this->team = Team::factory()->create();
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'ip' => '203.0.113.10']);
    PlatformDomain::resolveUsing(fn (string $host): array => ['203.0.113.10']);
});

afterEach(fn () => PlatformDomain::resolveUsing(null));

function platformService(Team $team, Server $server, string $project = 'Florería Luna'): Service
{
    $environment = Project::factory()->create(['team_id' => $team->id, 'name' => $project])->environments()->first();
    $service = Service::factory()->create([
        'server_id' => $server->id,
        'environment_id' => $environment->id,
        'docker_compose_raw' => PLATFORM_WORDPRESS,
        'compose_parsing_version' => '5',
    ]);
    $service->parse(isNew: true);

    return $service->fresh();
}

it('gives a new wordpress a readable subdomain of the base domain', function () {
    $service = platformService($this->team, $this->server);
    $service->parse();

    expect($service->publicHttpsUrl())->toBe('https://floreria-luna-wordpress.getcloud.sh')
        ->and($service->environment_variables()->where('key', 'SERVICE_URL_WORDPRESS')->first()->value)->toBe('https://floreria-luna-wordpress.getcloud.sh')
        ->and($service->environment_variables()->where('key', 'SERVICE_FQDN_WORDPRESS')->first()->value)->toBe('floreria-luna-wordpress.getcloud.sh');
});

it('numbers the subdomain when another service already uses it', function () {
    platformService($this->team, $this->server);

    expect(platformService($this->team, $this->server)->publicHttpsUrl())->toBe('https://floreria-luna-wordpress-2.getcloud.sh');
});

it('keeps the generated address when the base domain does not reach the server', function () {
    PlatformDomain::resolveUsing(fn (string $host): array => ['198.51.100.7']);

    expect(platformService($this->team, $this->server)->publicHttpsUrl())->toContain('.203.0.113.10.sslip.io');
});

it('respects the wildcard domain an admin set on the server', function () {
    $this->server->settings->update(['wildcard_domain' => 'https://apps.example.com']);

    expect(platformService($this->team, $this->server)->publicHttpsUrl())->toEndWith('.apps.example.com');
});

it('never changes an address that is already saved', function () {
    PlatformDomain::resolveUsing(fn (string $host): array => []);
    $service = platformService($this->team, $this->server);
    $before = $service->publicHttpsUrl();
    Cache::flush();
    PlatformDomain::resolveUsing(fn (string $host): array => ['203.0.113.10']);

    $service->parse();
    OdooGit::useHttps($service->fresh());

    expect($service->fresh()->publicHttpsUrl())->toBe($before)->toContain('sslip.io');
});

it('recognises only its own generated subdomains', function () {
    $service = platformService($this->team, $this->server);

    expect(PlatformDomain::isGenerated($service, 'wordpress', 'floreria-luna-wordpress-3.getcloud.sh'))->toBeTrue()
        ->and(PlatformDomain::isGenerated($service, 'wordpress', 'tienda.getcloud.sh'))->toBeFalse()
        ->and(PlatformDomain::isGenerated($service, 'wordpress', 'floreria-luna-wordpress.example.com'))->toBeFalse();
});

it('waits in the panel while the certificate is pending and opens the site when it is ready', function (string $status, int $code) {
    $this->mock(PublicHttps::class)->shouldReceive('status')->with('floreria-luna-wordpress.getcloud.sh')->andReturn($status);
    $service = platformService($this->team, $this->server);
    $user = User::factory()->create();
    $this->team->members()->attach($user->id, ['role' => 'owner']);
    $this->actingAs($user);
    session(['currentTeam' => $this->team]);

    // Called directly: any HTTP test request hits the cache-backed maintenance check, which needs Redis.
    $arguments = [Request::create('/'), $service->environment->project->uuid, $service->environment->uuid, $service->uuid];
    $response = app(ServiceOpenController::class)->show(...$arguments);
    $poll = app(ServiceOpenController::class)->status(...$arguments)->getContent();

    expect($response->getStatusCode())->toBe($code);
    if ($code === 302) {
        expect($response->headers->get('Location'))->toBe('https://floreria-luna-wordpress.getcloud.sh')
            ->and($poll)->toBe('ready');
    } else {
        expect($response->getContent())->toContain('data-gpsh-waiting')->toContain('/open/status')
            ->and($poll)->toBe('data-gpsh-waiting');
    }
})->with([
    'pending' => [PublicHttps::PENDING, 200],
    'ready' => [PublicHttps::READY, 302],
    'unreachable from the panel' => [PublicHttps::UNKNOWN, 302],
]);

it('is never an open redirect', function (string $url) {
    $service = platformService($this->team, $this->server);

    expect(ServiceOpenGate::target($service, $url))->toBeNull()
        ->and(ServiceOpenGate::href($service, $url))->toBe($url);
})->with(['https://evil.example', 'http://floreria-luna-wordpress.getcloud.sh', 'https://floreria-luna-wordpress.getcloud.sh@evil.example', 'javascript:alert(1)']);

it('hides the service from other teams', function () {
    $service = platformService($this->team, $this->server);

    app(ServiceOpenController::class)->show(Request::create('/'), 'other-project', $service->environment->uuid, $service->uuid);
})->throws(NotFoundHttpException::class);

it('covers any stopped service with the offline page on a managed traefik', function () {
    $this->server->proxy->type = 'TRAEFIK';
    $this->server->save();
    $service = platformService($this->team, $this->server->fresh());

    preg_match('/echo \'([^\']+)\'/', (string) OdooOfflinePage::installCommand($service), $match);

    expect(base64_decode($match[1] ?? ''))->toContain('Host(`floreria-luna-wordpress.getcloud.sh`)');
});
