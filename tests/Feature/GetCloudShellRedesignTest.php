<?php

use App\Actions\Service\StartService;
use App\Livewire\Dashboard;
use App\Livewire\Project\Index as ProjectIndex;
use App\Livewire\Project\Show;
use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Support\ResourceOverview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->updateOrCreate(['id' => 0], ['id' => 0]));

    $this->team = Team::factory()->create();
    $this->owner = User::factory()->create(['name' => 'Ariel Méndez']);
    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);
});

function redesignStoppedService(Team $team): Service
{
    $server = Server::factory()->create(['team_id' => $team->id]);
    $destination = StandaloneDocker::withoutEvents(fn () => StandaloneDocker::firstOrCreate(
        ['server_id' => $server->id, 'network' => 'coolify'],
        ['uuid' => (string) Str::uuid(), 'name' => 'test-docker'],
    ));
    $project = Project::factory()->create(['team_id' => $team->id, 'name' => 'OdooGP']);
    $environment = $project->environments()->first() ?? Environment::factory()->create(['project_id' => $project->id]);
    $uuid = 'kfkwdapyzvxvqty3gz8r3yov';

    return Service::factory()->create([
        'uuid' => $uuid,
        'name' => 'authentik-'.$uuid,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'environment_id' => $environment->id,
    ]);
}

it('shows the sidebar as one flat list with a day and night switch', function () {
    $navbar = file_get_contents(resource_path('views/components/navbar.blade.php'));

    expect($navbar)
        ->not->toContain('data-nav-more')
        ->not->toContain("{{ __('Work') }}")
        ->not->toContain("{{ __('Infrastructure') }}")
        ->toContain('data-theme-toggle')
        ->toContain('window.applyStoredTheme')
        ->and(strpos($navbar, "__('Projects')"))->toBeLessThan(strpos($navbar, "__('Servers')"))
        ->and(strpos($navbar, "__('Servers')"))->toBeLessThan(strpos($navbar, "__('Sources')"));
});

it('marks the shell so the light glass and night styles apply', function () {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
    $css = file_get_contents(resource_path('css/app.css'));

    expect($layout)->toContain('gc-shell')->toContain('gc-topbar')->toContain('gc-main')
        ->and($css)
        ->toContain('html[data-theme="light"] .gc-shell')
        ->toContain('backdrop-filter: blur(22px)')
        ->toContain('html[data-theme="dark"] .gc-shell .app-sidebar');
});

it('puts search and New in the top bar and drops the repeated footer', function () {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
    $search = file_get_contents(resource_path('views/livewire/global-search.blade.php'));

    expect($layout)
        ->toContain('data-topbar-actions')
        ->toContain("\$dispatch('open-global-search', { query: 'new' })")
        ->not->toContain('<footer class="mt-10 text-center')
        ->and($search)->toContain("openModal(event?.detail?.query || '')")
        // The palette's Alpine code lives inside x-data="…"; a double quote there ends the attribute
        // and prints the rest of the script as page text.
        ->and(preg_match('#<div x-data="(\{.*?\n\})"#s', $search, $block))->toBe(1)
        ->and(substr_count($block[1], '"'))->toBe(0);
});

it('keeps the animated sign-out form in the user menu', function () {
    expect(file_get_contents(resource_path('views/components/top-user-menu.blade.php')))->toContain('data-logout');
});

it('shows the status strip and lists a stopped service under needs attention with a readable name', function () {
    redesignStoppedService($this->team);

    Livewire::test(Dashboard::class)
        ->assertSee('Good', false)
        ->assertSeeHtml('data-status-strip')
        ->assertSeeHtml('data-needs-attention')
        ->assertSee('Authentik')
        ->assertSee('OdooGP')
        ->assertSee(__('Start'));
});

it('starts a stopped service from the dashboard', function () {
    $service = redesignStoppedService($this->team);
    StartService::shouldRun()->once();

    Livewire::test(Dashboard::class)
        ->call('startResource', 'service', $service->uuid)
        ->assertDispatched('success');
});

it('does not let a member start resources from the dashboard', function () {
    $service = redesignStoppedService($this->team);
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $this->actingAs($member);
    session(['currentTeam' => $this->team]);
    StartService::shouldRun()->never();

    Livewire::test(Dashboard::class)
        ->call('startResource', 'service', $service->uuid)
        ->assertNotDispatched('success');
});

it('lists every resource of the project in a dense table', function () {
    $service = redesignStoppedService($this->team);
    $project = $service->environment->project;

    Livewire::test(Show::class, ['project_uuid' => $project->uuid])
        ->assertSeeHtml('data-project-resources')
        ->assertSee('Authentik')
        ->assertSee($service->name);
});

it('shows four stat boxes on the dashboard with where to go next', function () {
    redesignStoppedService($this->team);

    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-status-strip')
        ->assertSeeHtml('gc-stat')
        ->assertSee(__('View all projects'))
        ->assertSee(__('View all servers'))
        ->assertSee(__('See which ones'))
        ->assertSeeHtml('id="needs-attention"');
});

it('puts service pages on one row of tabs with a More menu', function () {
    $tabs = file_get_contents(resource_path('views/components/service/configuration-sidebar.blade.php'));
    $configuration = file_get_contents(resource_path('views/livewire/project/service/configuration.blade.php'));
    $css = file_get_contents(resource_path('css/app.css'));

    expect($tabs)
        ->toContain('data-service-tabs')
        ->toContain('$primaryRoutes = match (true)')
        ->toContain("{{ \$activeMore ? \$activeMore['label'] : __('More') }}")
        ->toContain("'panel' => 'github'")
        ->not->toContain('<aside class="application-settings-navigation')
        ->and($configuration)
        ->toContain('<x-service.configuration-sidebar :service="$service" :current-route="$currentRoute" :panel="$odooPanel" />')
        ->not->toContain('<aside class="application-settings-navigation')
        ->and($css)->toContain('.grid:has(> [data-service-tabs])');
});

it('gives phones a bottom bar instead of the hamburger', function () {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

    expect($layout)
        ->toContain('data-mobile-tabbar')
        ->toContain("{{ __('Home') }}")
        ->toContain("{{ __('Menu') }}")
        ->toContain('x-on:click="open = true"')
        ->not->toContain('d="M4 6h16M4 12h16M4 18h16"');
});

it('renders the service tab row with the active page and the rest under More', function () {
    $service = redesignStoppedService($this->team);

    $html = Blade::render('<x-service.configuration-sidebar :service="$service" current-route="project.service.domains" />', ['service' => $service]);

    expect($html)
        ->toContain('data-service-tabs')
        ->toContain('aria-current="page"')
        ->toContain(__('Domains'))
        ->toContain(__('More'))
        ->toContain(__('Danger Zone'))
        ->toContain(route('project.service.domains', [
            'project_uuid' => $service->environment->project->uuid,
            'environment_uuid' => $service->environment->uuid,
            'service_uuid' => $service->uuid,
        ]));
});

it('keeps the active service tab readable on hover in night mode', function () {
    $source = file_get_contents(resource_path('views/components/service/configuration-sidebar.blade.php'));

    expect(substr_count($source, 'dark:bg-white dark:text-neutral-900 dark:hover:text-neutral-900'))->toBe(2);
});

/**
 * A service whose only container reports the given status.
 */
function redesignServiceWithStatus(Team $team, string $status): Service
{
    $service = redesignStoppedService($team);
    ServiceApplication::create(['service_id' => $service->id, 'name' => 'web', 'image' => 'nginx:alpine'])
        ->forceFill(['status' => $status])
        ->save();

    return $service;
}

it('never says everything is running while a resource is failing or still starting', function (string $status, string $headline) {
    redesignServiceWithStatus($this->team, $status);

    Livewire::test(Dashboard::class)
        ->assertDontSee('Everything is running.')
        ->assertDontSee('Everything else is fine.')
        ->assertSee($headline);
})->with([
    'failing' => ['running (unhealthy)', '1 resource needs attention.'],
    'starting' => ['starting (unknown)', '1 resource is starting.'],
    'stopped' => ['exited', '1 resource needs attention.'],
]);

it('says everything is running when every resource is healthy', function () {
    redesignServiceWithStatus($this->team, 'running (healthy)');

    Livewire::test(Dashboard::class)
        ->assertSee('Everything is running.')
        ->assertDontSeeHtml('data-needs-attention');
});

it('shows the state of each resource that needs attention on phones too', function () {
    redesignServiceWithStatus($this->team, 'running (unhealthy)');

    Livewire::test(Dashboard::class)
        ->assertSeeHtmlInOrder(['data-needs-attention', 'data-mobile-state', 'Needs a look']);
});

it('keeps muted text readable on the light theme', function (string $token) {
    $css = file_get_contents(resource_path('css/letify-light.css'));
    expect(preg_match('/'.preg_quote($token, '/').':\s*(#[0-9a-f]{6});/i', $css, $match))->toBe(1);

    $luminance = function (string $hex): float {
        $channels = array_map(function (string $pair): float {
            $value = hexdec($pair) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split(ltrim($hex, '#'), 2));

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    };

    // #eef2f7 is the page canvas, the darkest light surface muted text sits on.
    expect(($luminance('#eef2f7') + 0.05) / ($luminance($match[1]) + 0.05))->toBeGreaterThanOrEqual(4.5);
})->with(['--color-neutral-400', '--color-neutral-500', '--color-nav-muted']);

it('routes every small text size through the type scale', function () {
    $css = file_get_contents(resource_path('css/app.css'));

    expect($css)
        ->toContain('--type-fine: calc(11px + (var(--font-delta) * 1px))')
        ->toContain('.text-\[9px\],')
        ->toContain('.text-\[11px\]\!,');
});

it('lets keyboard users skip the menu and land on the page content', function () {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

    expect($layout)
        ->toContain('<a href="#main-content" data-skip-link')
        ->toContain("{{ __('Skip to content') }}")
        ->toContain('<main id="main-content" tabindex="-1"')
        ->and(strpos($layout, 'data-skip-link'))->toBeLessThan(strpos($layout, '<header'));
});

it('shows counts, pages and sorting of the projects list in Spanish', function () {
    app()->setLocale('es');
    Project::factory()->create(['team_id' => $this->team->id]);

    Livewire::test(ProjectIndex::class)
        ->assertSeeHtml(':n entornos')
        ->assertSeeHtml('1 recurso')
        ->assertSeeHtml('${rangeEnd} de ${filteredProjects.length}')
        ->assertDontSeeHtml("'envs'")
        ->assertDontSeeHtml('Most resources')
        ->assertDontSeeHtml('Add resource to');
});

it('does not leave an English "of" in any table footer', function () {
    $offenders = collect(File::allFiles(resource_path('views')))
        ->reject(fn ($file) => str_contains($file->getPathname(), '/emails/'))
        ->filter(fn ($file) => preg_match('/(\}|\}\}) of (\$\{|\{\{)/', $file->getContents()) === 1)
        ->map->getRelativePathname()
        ->values()
        ->all();

    expect($offenders)->toBe([]);
});

it('leaves the internal GitHub modules record out of resource lists and counts', function () {
    $service = redesignServiceWithStatus($this->team, 'running (healthy)');
    $environment = $service->environment;
    $addons = Application::factory()->create([
        'name' => 'odoo-addons-production',
        'environment_id' => $environment->id,
        'destination_id' => $service->destination_id,
        'destination_type' => $service->destination_type,
        'status' => 'exited:unhealthy',
        'is_odoo_addons' => true,
    ]);
    $parameters = ['project_uuid' => $environment->project->uuid];

    Livewire::test(Dashboard::class)
        ->assertSee('Everything is running.')
        ->assertDontSee('odoo-addons-production')
        ->assertDontSeeHtml('data-needs-attention');

    expect(ResourceOverview::rows($environment->project->fresh())->pluck('uuid')->all())->toBe([$service->uuid])
        ->and(Livewire::test(ProjectIndex::class)->viewData('projectsJs')[0]['resourceCount'])->toBe(1)
        ->and(Livewire::test(Show::class, $parameters)->get('environmentPayload')[0]['resourceCount'])->toBe(1);

    // Hidden, never removed: the webhook and the Deployments tab still need it.
    expect(Application::query()->whereKey($addons->id)->exists())->toBeTrue()
        ->and($environment->applications()->count())->toBe(1);
});

it('still lists ordinary applications', function () {
    $service = redesignServiceWithStatus($this->team, 'running (healthy)');
    $application = Application::factory()->create([
        'name' => 'my-app',
        'environment_id' => $service->environment_id,
        'destination_id' => $service->destination_id,
        'destination_type' => $service->destination_type,
        'status' => 'exited',
    ]);

    Livewire::test(Dashboard::class)->assertSee('my-app')->assertSeeHtml('data-needs-attention');
    expect(Application::query()->withoutOdooAddons()->pluck('id')->all())->toBe([$application->id]);
});
