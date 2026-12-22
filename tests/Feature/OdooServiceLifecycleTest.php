<?php

use App\Actions\Odoo\ProvisionOdooEnvironment;
use App\Jobs\AssociateOdooGithubRepositoryJob;
use App\Jobs\DeleteResourceJob;
use App\Jobs\LaunchOdooProjectJob;
use App\Livewire\Project\Service\Configuration;
use App\Livewire\Project\Shared\Danger;
use App\Models\Application;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooGit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    seedOdooComposeVersions();
    Process::fake(['*' => Process::result(output: '')]);

    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $owner->teams()->attach($team, ['role' => 'owner']);
    $this->actingAs($owner);
    session(['currentTeam' => $team]);

    $this->project = Project::factory()->create(['team_id' => $team->id]);
    $this->project->enableOdoo('18');
    $this->environment = $this->project->environments()->where('name', 'production')->first();
    $this->githubApp = GithubApp::create([
        'name' => 'Acme GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 456,
        'team_id' => $team->id,
        'is_public' => false,
    ]);
    OdooGit::assign($this->project, $this->githubApp, 'acme/odoo', 99, ['main'], [$this->environment->id => 'main']);

    $key = PrivateKey::factory()->create(['team_id' => $team->id]);
    $server = Server::factory()->create(['team_id' => $team->id, 'private_key_id' => $key->id]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();
    ProvisionOdooEnvironment::run($this->environment, $destination, 'odoo.cliente.com');

    $this->service = $this->environment->services()->get()->first(fn ($row): bool => $row->supportsOdooJupyter());
});

it('asks for the environment name, not the technical service name, to delete an Odoo service', function () {
    Livewire::test(Danger::class, ['resource' => $this->service])
        ->assertSet('resourceName', 'production')
        ->assertDontSee('confirmationText="'.$this->service->name.'"', false);
});

it('deletes the GitHub modules helper together with the Odoo service', function () {
    $addons = OdooGit::ensureAddonsApplication($this->environment->fresh(), $this->service);
    expect($addons)->toBeInstanceOf(Application::class);

    $this->service->delete();
    (new DeleteResourceJob($this->service))->handle();

    expect(Application::withTrashed()->find($addons->id))->toBeNull()
        ->and($this->environment->fresh()->odooBranch->addons_application_id)->toBeNull();
});

/**
 * Render the top breadcrumb as it appears on a named service route.
 */
function odooBreadcrumbOn(object $test, string $routeName, array $query = []): string
{
    $parameters = [
        'project_uuid' => $test->project->uuid,
        'environment_uuid' => $test->environment->uuid,
        'service_uuid' => $test->service->uuid,
    ];
    $request = Request::create(route($routeName, [...$parameters, ...$query]));
    $route = app('router')->getRoutes()->getByName($routeName);
    $route->bind($request);
    $request->setRouteResolver(fn () => $route);
    app()->instance('request', $request);

    return Blade::render('<x-top-breadcrumb />');
}

it('shows Odoo-style breadcrumbs: project and environment as links, then the current section', function () {
    $html = odooBreadcrumbOn($this, 'project.service.deployments');

    expect($html)->toContain('data-breadcrumb-link="project"')
        ->and($html)->toContain('data-breadcrumb-link="environment"')
        ->and($html)->toContain(e(route('project.show', ['project_uuid' => $this->project->uuid, 'environment' => $this->environment->uuid])))
        ->and($html)->toContain('data-breadcrumb-current')
        ->and($html)->toContain(__('Deployments'));

    expect(odooBreadcrumbOn($this, 'project.service.configuration', ['odooPanel' => 'github']))
        ->toMatch('/data-breadcrumb-current[^>]*>GitHub</');
});

it('drops the back pill from the service tabs now that the breadcrumb leads back', function () {
    $html = (string) $this->blade(
        '<x-service.configuration-sidebar :service="$service" current-route="project.service.configuration" panel="github" />',
        ['service' => $this->service],
    );

    expect($html)->not->toContain('data-service-back');
});

function odooConfigurationFor(object $test): Configuration
{
    $component = new Configuration;
    $component->service = $test->service;
    $component->project = $test->project;
    $component->environment = $test->environment;

    return $component;
}

it('links an existing repository on a first launch without starting Odoo, then asks what to do', function () {
    Queue::fake();
    $this->githubApp->update(['private_key_id' => PrivateKey::query()->value('id')]);
    $component = odooConfigurationFor($this);
    $component->odooGithubConnected = true;
    $component->odooGithubAppId = $this->githubApp->id;
    $component->awaitingRepositoryChoice = true;
    $component->odooRepoMode = 'existing';
    $component->odooRepositoryFullName = 'acme/clientes';
    $component->odooRepositoryId = 7;
    $component->odooBranch = 'produccion';
    $component->odooGithubBranches = ['produccion'];

    $component->associateOdooRepository();

    expect($component->odooNextStep)->toBeTrue();
    Queue::assertPushed(AssociateOdooGithubRepositoryJob::class, fn (AssociateOdooGithubRepositoryJob $job): bool => $job->startLaunch === false);
    Queue::assertNotPushed(LaunchOdooProjectJob::class);
});

it('opens the restore wizard when the user picks restore after linking GitHub', function () {
    $component = odooConfigurationFor($this);
    $component->odooNextStep = true;

    $response = $component->restoreDatabaseAfterGithub();

    expect($component->odooNextStep)->toBeFalse()
        ->and($response->getTargetUrl())->toBe(route('project.odoo.migrate', [
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $this->environment->uuid,
        ]));
});

it('starts a clean Odoo when the user picks clean after linking GitHub', function () {
    Queue::fake();
    $component = odooConfigurationFor($this);
    $component->odooNextStep = true;

    $component->launchCleanAfterGithub();

    expect($component->odooNextStep)->toBeFalse();
    Queue::assertPushed(LaunchOdooProjectJob::class);
});
