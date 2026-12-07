<?php

use App\Http\Controllers\OdooOfflineController;
use App\Models\InstanceSettings;
use App\Models\Service;
use App\Support\OdooJupyter;
use App\Support\OdooOfflinePage;
use App\Support\ServiceTemplateCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
});

it('serves a branded, cookie-less page while an instance is not running', function () {
    // Called directly: any HTTP test request hits the cache-backed maintenance check, which needs Redis.
    $response = app(OdooOfflineController::class)();
    $body = (string) $response->getContent();

    expect($response->getStatusCode())->toBe(503)
        ->and($response->headers->get('Retry-After'))->toBe('15')
        ->and($response->headers->getCookies())->toBe([])
        ->and($body)->toContain('Esta instancia no está corriendo en este momento.')
        ->and($body)->toContain('data-gpsh-waiting')
        ->and($body)->not->toContain('__GPSH_WAITING_MESSAGE__');

    $route = app('router')->getRoutes()->getByName('odoo.offline');
    expect('/'.$route->uri())->toBe(OdooOfflinePage::PATH)
        ->and($route->gatherMiddleware())->not->toContain('web')
        ->and($route->gatherMiddleware())->not->toContain('auth:sanctum');
});

it('routes the odoo domain to the offline page only as a lowest-priority fallback', function () {
    $service = new Service;
    $service->uuid = 'abc123';

    $yaml = OdooOfflinePage::configuration($service, 'Odoogp.GetCloud.sh', 'https://app.getcloud.sh/', 'letsencrypt');
    $config = Yaml::parse((string) $yaml);
    $router = $config['http']['routers']['getcloud-offline-abc123'];

    expect($router['rule'])->toBe('Host(`odoogp.getcloud.sh`)')
        ->and($router['priority'])->toBe(1)
        ->and($router['entryPoints'])->toBe(['https'])
        ->and($router['tls']['certresolver'])->toBe('letsencrypt')
        ->and($config['http']['middlewares']['getcloud-offline-abc123-path']['replacePath']['path'])->toBe(OdooOfflinePage::PATH)
        ->and($config['http']['services']['getcloud-offline-abc123']['loadBalancer']['servers'][0]['url'])->toBe('https://app.getcloud.sh')
        ->and($config['http']['services']['getcloud-offline-abc123']['loadBalancer']['passHostHeader'])->toBeFalse();
});

it('refuses hosts and panel urls that are not plain hostnames', function (string $host, string $panel) {
    $service = new Service;
    $service->uuid = 'abc123';

    expect(OdooOfflinePage::configuration($service, $host, $panel, null))->toBeNull();
})->with([
    ['odoo.example.com`) || Host(`evil.com', 'https://app.getcloud.sh'],
    ['localhost', 'https://app.getcloud.sh'],
    ['odoo.example.com', 'https://app.getcloud.sh/path'],
]);

it('keeps the default waiting page placeholder for the container script', function () {
    expect(OdooJupyter::waitingPageMarkup())
        ->toContain('__GPSH_WAITING_MESSAGE__')
        ->toContain('Esta página se actualiza sola.');
});

it('does not rewrite an unchanged admin password on restart', function () {
    $command = OdooJupyter::launchCommand('mi_empresa_production');

    expect($command)->toContain('admin._crypt_context().verify(candidate, stored)')
        ->and($command)->toContain('applied = param_get("gpsh.admin_password_applied")')
        ->and($command)->toContain('elif not applied and stored and not matches("admin"):')
        ->and($command)->toContain('Estamos actualizando tu instancia. Vuelve en unos segundos.')
        ->and($command)->toContain('self.send_response(503)');
});

it('lets odoo record admin password changes so a restart never signs the admin out', function () {
    $command = OdooJupyter::launchCommand('mi_empresa_production');

    expect($command)->toContain('chown odoo:odoo /mnt/extra-addons/.gpsh /mnt/extra-addons/.gpsh/admin_password')
        ->and($command)->toContain("gpsh_set(self.env['ir.config_parameter'].sudo(), 'gpsh.admin_password_applied'");
});

it('reads odoo settings on odoo 20 builds without get_param and on older ones', function () {
    $command = OdooJupyter::launchCommand('mi_empresa_production');

    expect($command)->toContain('getattr(params, "get_str", None) or params.get_param')
        ->and($command)->toContain('getattr(params, "set_str", None) or params.set_param')
        ->and($command)->toContain("getattr(params, 'get_str', None) or params.get_param")
        ->and($command)->not->toMatch('/(?<!or )params\.(get|set)_param\(|param\.(get|set)_param\(|sudo\(\)\.(get|set)_param\(/');
});

it('lists the ten popular services first, in rank order', function () {
    $options = collect(ServiceTemplateCatalog::launchOptions());
    $available = collect(ServiceTemplateCatalog::POPULAR_SERVICES)
        ->filter(fn (string $name): bool => $options->contains('value', $name))
        ->values()
        ->all();

    expect(count(ServiceTemplateCatalog::POPULAR_SERVICES))->toBe(10)
        ->and($available)->toBe(ServiceTemplateCatalog::POPULAR_SERVICES)
        ->and($options->take(10)->pluck('value')->all())->toBe(ServiceTemplateCatalog::POPULAR_SERVICES)
        ->and($options->firstWhere('value', 'chatwoot')['popular'])->toBeTrue()
        ->and($options->first(fn (array $row): bool => ! in_array($row['value'], ServiceTemplateCatalog::POPULAR_SERVICES, true))['popular'])->toBeFalse();
});
