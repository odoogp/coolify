<?php

use App\Livewire\Workspace\Platform;
use App\Livewire\Workspace\Settings;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\S3Storage;
use App\Models\Team;
use App\Models\User;
use App\Support\WorkspaceNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->updateOrCreate(['id' => 0], ['id' => 0]));
    config()->set('constants.coolify.self_hosted', true);

    $this->team = Team::factory()->create(['name' => 'Client team']);
    $this->client = User::factory()->create();
    $this->client->teams()->detach();
    $this->team->members()->attach($this->client->id, ['role' => 'owner']);
});

function navigationSignIn(User $user, Team $team): void
{
    test()->actingAs($user->fresh());
    session(['currentTeam' => $team]);
}

function navigationRootTeam(): Team
{
    return Team::find(0) ?? Team::factory()->create(['id' => 0, 'name' => 'Root Team']);
}

function navigationPlatformUser(string $role): User
{
    $user = User::factory()->create();
    $user->teams()->detach();
    navigationRootTeam()->members()->attach($user->id, ['role' => $role]);
    navigationSignIn($user, navigationRootTeam());

    return $user;
}

/**
 * Render a shell component as it appears on a named route.
 */
function navigationRenderOn(string $component, string $routeName, array $parameters = []): string
{
    $request = Request::create(route($routeName, $parameters));
    $route = app('router')->getRoutes()->getByName($routeName);
    $route->bind($request);
    $request->setRouteResolver(fn () => $route);
    app()->instance('request', $request);

    return Blade::render("<{$component} />");
}

/**
 * @return list<string>
 */
function navigationSidebarKeys(string $html): array
{
    preg_match_all('/data-nav-item="([a-z]+)"/', $html, $matches);

    return $matches[1];
}

it('gives a client five places in the sidebar and keeps platform tools out', function () {
    navigationSignIn($this->client, $this->team);

    expect(navigationSidebarKeys(navigationRenderOn('x-navbar', 'dashboard')))
        ->toBe(['home', 'projects', 'servers', 'billing', 'settings']);
});

it('adds Platform to the sidebar of the platform owner', function () {
    navigationPlatformUser('owner');

    expect(navigationSidebarKeys(navigationRenderOn('x-navbar', 'dashboard')))
        ->toBe(['home', 'projects', 'servers', 'billing', 'platform', 'settings']);
});

it('highlights the sidebar entry a page belongs to', function (string $route, string $entry) {
    navigationPlatformUser('owner');
    $html = navigationRenderOn('x-navbar', $route);

    preg_match_all('/data-nav-item="([a-z]+)"[^>]*aria-current="page"/', $html, $matches);

    expect($matches[1])->toBe([$entry]);
})->with([
    ['dashboard', 'home'],
    ['project.index', 'projects'],
    ['server.index', 'servers'],
    ['server.billing', 'billing'],
    ['settings.getodoo-purchases', 'billing'],
    ['workspace.settings', 'settings'],
    ['team.index', 'settings'],
    ['notifications.email', 'settings'],
    ['storage.index', 'settings'],
    ['security.private-key.index', 'settings'],
    ['destination.index', 'settings'],
    ['platform.index', 'platform'],
    ['settings.index', 'platform'],
    ['source.all', 'platform'],
    ['terminal', 'platform'],
]);

it('lists every page that left the sidebar inside Settings', function () {
    navigationSignIn($this->client, $this->team);

    Livewire::test(Settings::class)
        ->assertOk()
        ->assertSeeHtml([
            'href="'.route('team.index').'"',
            'href="'.route('notifications.email').'"',
            'href="'.route('server.billing').'"',
            'href="'.route('storage.index').'"',
            'href="'.route('security.private-key.index').'"',
            'href="'.route('shared-variables.index').'"',
            'href="'.route('destination.index').'"',
            'href="'.route('tags.show').'"',
            'href="'.route('terminal').'"',
        ])
        ->assertDontSeeHtml('href="'.route('settings.index').'"')
        ->assertDontSeeHtml('href="'.route('source.all').'"');
});

it('hides billing and the terminal from a plain member', function () {
    $member = User::factory()->create();
    $member->teams()->detach();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    navigationSignIn($member, $this->team);

    Livewire::test(Settings::class)
        ->assertSeeHtml('href="'.route('team.index').'"')
        ->assertDontSeeHtml('href="'.route('server.billing').'"')
        ->assertDontSeeHtml('href="'.route('terminal').'"');
});

it('shows the platform tools to the platform owner', function () {
    navigationPlatformUser('owner');

    Livewire::test(Platform::class)
        ->assertOk()
        ->assertSeeHtml([
            'href="'.route('settings.index').'"',
            'href="'.route('source.all').'"',
            'href="'.route('terminal').'"',
            'href="'.route('gpsh.owner-jupyter').'"',
        ]);

    expect(WorkspaceNavigation::settingsGroups()->flatten(1)->pluck('href'))->not->toContain(route('terminal'));
});

it('shows a platform admin only what they could already open', function () {
    navigationPlatformUser('admin');

    Livewire::test(Platform::class)
        ->assertSeeHtml('href="'.route('settings.index').'"')
        ->assertDontSeeHtml('href="'.route('source.all').'"')
        ->assertDontSeeHtml('href="'.route('gpsh.owner-jupyter').'"');
});

it('does not open the Platform page for a client', function () {
    navigationSignIn($this->client, $this->team);

    Livewire::test(Platform::class)->assertForbidden();
});

it('opens the terminal with a full page load', function () {
    navigationPlatformUser('owner');

    expect(Livewire::test(Platform::class)->html())
        ->not->toMatch('/<a[^>]*href="'.preg_quote(route('terminal'), '/').'"[^>]*wire:navigate/');
});

it('leaves the top bar empty on the main pages', function (string $route) {
    navigationPlatformUser('owner');

    expect(navigationRenderOn('x-top-breadcrumb', $route))->not->toContain('data-breadcrumb-link')
        ->not->toContain('data-breadcrumb-current');
})->with(['dashboard', 'project.index', 'server.index', 'server.billing', 'workspace.settings', 'platform.index', 'profile']);

it('leads back from an inner page to where it is listed', function (string $route, string $area, string $label) {
    navigationPlatformUser('owner');
    $html = navigationRenderOn('x-top-breadcrumb', $route);

    expect($html)->toMatch('/href="'.preg_quote(route($area), '/').'"[^>]*data-breadcrumb-link="area"/')
        ->toMatch('/data-breadcrumb-current[^>]*>'.preg_quote(e(__($label)), '/').'</');
})->with([
    ['team.member.index', 'workspace.settings', 'Team'],
    ['notifications.slack', 'workspace.settings', 'Notifications'],
    ['security.api-tokens', 'workspace.settings', 'Keys & Tokens'],
    ['settings.email', 'platform.index', 'Platform settings'],
    ['source.all', 'platform.index', 'Sources'],
]);

it('links the list a storage belongs to and keeps its live state', function () {
    navigationSignIn($this->client, $this->team);
    $storage = S3Storage::withoutEvents(fn () => S3Storage::unguarded(fn () => S3Storage::query()->create([
        'uuid' => 'storage-in-top-bar',
        'name' => 'Backups',
        'region' => 'us-east-1',
        'key' => 'key',
        'secret' => 'secret',
        'bucket' => 'bucket',
        'endpoint' => 'https://s3.example.com',
        'is_usable' => true,
        'team_id' => $this->team->id,
    ])));

    expect(navigationRenderOn('x-top-breadcrumb', 'storage.show', ['storage_uuid' => $storage->uuid]))
        ->toMatch('/href="'.preg_quote(route('storage.index'), '/').'"[^>]*data-breadcrumb-link="list"/')
        ->toContain('Backups')
        ->toContain('storage-status-changed');
});

it('starts a project path at Projects and only lets the environment change', function () {
    navigationSignIn($this->client, $this->team);
    $project = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'OdooGP']);
    $environment = $project->environments()->first() ?? Environment::factory()->create(['project_id' => $project->id]);
    $parameters = ['project_uuid' => $project->uuid, 'environment_uuid' => $environment->uuid];

    $single = navigationRenderOn('x-top-breadcrumb', 'project.resource.index', $parameters);
    Environment::factory()->create(['project_id' => $project->id, 'name' => 'staging']);
    $several = navigationRenderOn('x-top-breadcrumb', 'project.resource.index', $parameters);

    expect($single)
        ->toMatch('/href="'.preg_quote(route('project.index'), '/').'"[^>]*data-breadcrumb-link="area"/')
        ->toContain('data-breadcrumb-link="project"')
        ->toContain('data-breadcrumb-link="environment"')
        ->not->toContain('data-switch-environment')
        ->not->toContain(__('Switch project'))
        ->and($several)->toContain('data-switch-environment')->toContain('staging');
});

it('offers the team list in the account menu only to people with several teams', function () {
    navigationSignIn($this->client, $this->team);
    expect(Blade::render('<x-top-user-menu />'))->not->toContain('data-team-switcher');

    $second = Team::factory()->create(['name' => 'Second team']);
    $second->members()->attach($this->client->id, ['role' => 'member']);
    navigationSignIn($this->client, $this->team);

    expect(Blade::render('<x-top-user-menu />'))->toContain('data-team-switcher');
    Livewire::test('switch-team')->assertSee('Client team')->assertSee('Second team');
});

it('shows the navigation in Spanish', function () {
    app()->setLocale('es');
    navigationPlatformUser('owner');

    Livewire::test(Settings::class)->assertSee(['Ajustes', 'Su cuenta', 'Conexiones', 'Avanzado', 'Quién puede entrar y qué puede hacer']);
    Livewire::test(Platform::class)->assertSee(['Plataforma', 'Ajustes de la plataforma']);
});
