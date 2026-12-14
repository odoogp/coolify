<?php

use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\OdooEnvironmentBranch;
use App\Models\Project;
use App\Models\Team;
use App\Support\OdooGit;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create([
        'id' => 0,
        'odoo_base_domain' => 'getcloud.sh',
        'fqdn' => 'https://app.getcloud.sh',
    ]));
    seedOdooComposeVersions();
    $this->team = Team::factory()->create();
});

function odooProjectNamed(Team $team, string $name): Project
{
    return Project::factory()->create(['team_id' => $team->id, 'name' => $name]);
}

it('gives a launched odoo the project name as subdomain instead of a generated sslip address', function () {
    $project = odooProjectNamed($this->team, 'Demo Odoo 20');

    $project->enableOdoo('20');

    $production = $project->fresh()->productionEnvironment();
    expect($project->fresh()->odooProfile->subdomain)->toBe('demo-odoo-20')
        ->and(OdooGit::hostFor($project->fresh(), $production))->toBe('demo-odoo-20.getcloud.sh');
});

it('numbers the subdomain when another project or environment already uses it', function () {
    odooProjectNamed($this->team, 'Acme')->enableOdoo('20');
    $second = odooProjectNamed($this->team, 'Acme');
    OdooEnvironmentBranch::query()->create([
        'environment_id' => $second->environments()->first()->id,
        'git_branch' => 'main',
        'subdomain' => 'acme-2',
        'status' => 'idle',
    ]);

    $second->enableOdoo('20');

    expect($second->fresh()->odooProfile->subdomain)->toBe('acme-3');
});

it('never takes a platform name or the panel host, and keeps a subdomain already chosen', function () {
    $app = odooProjectNamed($this->team, 'App');
    $app->enableOdoo('20');
    expect($app->fresh()->odooProfile->subdomain)->toBe('app-2');

    $chosen = odooProjectNamed($this->team, 'Chosen');
    $chosen->enableOdoo('20');
    $chosen->odooProfile->update(['subdomain' => 'mi-empresa']);
    $chosen->enableOdoo('20');
    expect($chosen->fresh()->odooProfile->subdomain)->toBe('mi-empresa');
});

it('leaves the subdomain empty when the instance has no odoo base domain', function () {
    instanceSettings()->update(['odoo_base_domain' => null]);
    $project = odooProjectNamed($this->team, 'Sin dominio');

    $project->enableOdoo('20');

    expect($project->fresh()->odooProfile->subdomain)->toBeNull();
});

it('gives a second production environment its own host instead of sharing the project one', function () {
    $project = odooProjectNamed($this->team, 'OdooGP');
    $project->enableOdoo('20');
    $project->odooProfile->update(['subdomain' => 'odoogp']);
    $main = $project->productionEnvironment();
    $extra = $project->environments()->create(['name' => 'odooh', 'role' => Environment::ROLE_PRODUCTION]);
    $staging = $project->environments()->create(['name' => 'staging-1', 'role' => Environment::ROLE_STAGING]);

    expect(OdooGit::hostFor($project->fresh(), $main))->toBe('odoogp.getcloud.sh')
        ->and(OdooGit::hostFor($project->fresh(), $extra))->toBe('odooh.getcloud.sh')
        ->and(OdooGit::hostFor($project->fresh(), $staging))->toBe('odoogp-staging-1-'.$staging->id.'.getcloud.sh');
});

it('does not let another production environment rewrite the project subdomain', function () {
    $project = odooProjectNamed($this->team, 'OdooGP');
    $project->enableOdoo('20');
    $project->odooProfile->update(['subdomain' => 'odoogp']);
    $extra = $project->environments()->create(['name' => 'odoogp19', 'role' => Environment::ROLE_PRODUCTION]);

    expect(OdooGit::isMainProduction($project, $project->productionEnvironment()))->toBeTrue()
        ->and(OdooGit::isMainProduction($project, $extra))->toBeFalse();

    $source = file_get_contents(app_path('Livewire/Project/Service/Domains.php'));
    expect($source)->toContain('$environment->isProduction() && OdooGit::isMainProduction($project, $environment)');
});
