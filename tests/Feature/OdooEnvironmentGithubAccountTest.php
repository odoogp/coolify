<?php

use App\Jobs\SyncStagingBranchJob;
use App\Livewire\Project\Service\Configuration;
use App\Models\Application;
use App\Models\Environment;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\OdooEnvironmentBranch;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooGit;
use App\Support\OdooRepositoryAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/**
 * GitHub with two personal accounts: installation 111 only sees acme/*, installation 222 only hr-team/*.
 */
function fakeTwoGithubAccounts(): void
{
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $url = $request->url();
        if (str_ends_with($url, '/zen')) {
            return Http::response('ok', 200, ['Date' => now()->toRfc7231String()]);
        }
        if (preg_match('#/app/installations/(\d+)/access_tokens#', $url, $match) === 1) {
            return Http::response(['token' => 'token-'.$match[1]], 201);
        }
        if (preg_match('#/app/installations/(\d+)$#', $url, $match) === 1) {
            return Http::response(['account' => ['login' => $match[1] === '111' ? 'acme' : 'hr-team', 'type' => 'User']]);
        }
        $installation = str_contains((string) $request->header('Authorization')[0], 'token-222') ? '222' : '111';
        $owner = $installation === '222' ? 'hr-team' : 'acme';
        if (str_contains($url, '/installation/repositories')) {
            return Http::response(['total_count' => 1, 'repositories' => [[
                'id' => $installation === '222' ? 22 : 11,
                'name' => $installation === '222' ? 'hr' : 'odoo',
                'full_name' => $installation === '222' ? 'hr-team/hr' : 'acme/odoo',
                'owner' => ['login' => $owner],
                'default_branch' => 'main',
            ]]]);
        }
        if (! str_contains($url, '/repos/'.$owner.'/')) {
            return Http::response(['message' => 'Not Found'], 404);
        }
        if (str_contains($url, '/branches')) {
            return Http::response([['name' => 'main'], ['name' => 'rh']]);
        }

        return Http::response([]);
    });
}

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    seedOdooComposeVersions();
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->project->enableOdoo('20', 3, false);
    $this->project->createNextStagingEnvironment();
    $this->production = $this->project->environments()->where('name', 'production')->firstOrFail();
    $this->staging = $this->project->environments()->where('name', 'staging-1')->firstOrFail();

    openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $pem);
    $this->key = PrivateKey::create(['name' => 'github', 'private_key' => $pem, 'team_id' => $this->team->id, 'is_git_related' => true]);
    $app = fn (string $name, int $installation): GithubApp => GithubApp::create([
        'name' => $name,
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => $installation,
        'private_key_id' => $this->key->id,
        'team_id' => $this->team->id,
        'user_id' => $this->user->id,
        'is_public' => false,
    ]);
    $this->acme = $app('acme-account', 111);
    $this->hr = $app('hr-account', 222);
});

function odooServiceFor(Environment $environment, Team $team, PrivateKey $key): Service
{
    $server = Server::factory()->create(['team_id' => $team->id, 'private_key_id' => $key->id]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->first()
        ?? StandaloneDocker::factory()->create(['server_id' => $server->id]);
    $compose = "services:\n  odoo:\n    image: odoo:20\n  postgresql:\n    image: postgres:16-alpine\n";

    return Service::create([
        'name' => 'odoo-'.$environment->name,
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'service_type' => 'odoo',
        'docker_compose_raw' => $compose,
        'docker_compose' => $compose,
        'jupyter_enabled' => true,
    ]);
}

it('keeps the github account of each environment when they follow repositories of different accounts', function () {
    odooServiceFor($this->staging, $this->team, $this->key);
    OdooGit::attachExisting($this->project, $this->acme, 'acme/odoo', 11, ['main'], $this->production, 'main');
    OdooGit::attachExisting($this->project, $this->hr, 'hr-team/hr', 22, ['main', 'rh'], $this->staging, 'rh');

    expect(OdooGit::environmentGithubApp($this->production->fresh())->id)->toBe($this->acme->id)
        ->and(OdooGit::environmentGithubApp($this->staging->fresh())->id)->toBe($this->hr->id)
        ->and((int) $this->project->odooProfile->fresh()->github_app_id)->toBe($this->acme->id);

    // The addons application carries the account, so pushes and clones use it.
    $application = Application::query()->where('is_odoo_addons', true)->sole();
    expect((int) $application->source_id)->toBe($this->hr->id)
        ->and($application->git_repository)->toBe('hr-team/hr');
});

it('falls back to the project account when the environment has none', function () {
    $this->project->odooProfile->update(['github_app_id' => $this->acme->id, 'git_repository' => 'acme/odoo', 'repository_id' => 11]);
    OdooEnvironmentBranch::query()->create(['environment_id' => $this->staging->id, 'git_branch' => 'rh']);

    expect(OdooGit::environmentGithubApp($this->staging->fresh())->id)->toBe($this->acme->id);
});

it('repairs an environment whose repository belongs to another account without touching the others', function () {
    fakeTwoGithubAccounts();
    $this->project->odooProfile->update(['github_app_id' => $this->acme->id, 'git_repository' => 'acme/odoo', 'repository_id' => 11]);
    OdooEnvironmentBranch::query()->create(['environment_id' => $this->production->id, 'git_branch' => 'main']);
    OdooEnvironmentBranch::query()->create([
        'environment_id' => $this->staging->id, 'git_branch' => 'rh',
        'git_repository' => 'hr-team/hr', 'repository_id' => 22, 'github_app_id' => $this->acme->id,
    ]);

    expect(OdooGit::useAccountForEnvironment($this->staging->fresh(), $this->hr, $this->user->id))->toBeTrue()
        ->and(OdooGit::environmentGithubApp($this->staging->fresh())->id)->toBe($this->hr->id)
        ->and(OdooGit::environmentGithubApp($this->production->fresh())->id)->toBe($this->acme->id)
        ->and((int) $this->project->odooProfile->fresh()->github_app_id)->toBe($this->acme->id);
});

it('keeps the current link when the chosen account cannot read the repository', function () {
    fakeTwoGithubAccounts();
    OdooGit::attachExisting($this->project, $this->acme, 'acme/odoo', 11, ['main'], $this->production, 'main');

    expect(OdooGit::useAccountForEnvironment($this->production->fresh(), $this->hr, $this->user->id))->toBeFalse()
        ->and(OdooGit::environmentGithubApp($this->production->fresh())->id)->toBe($this->acme->id);
});

it('moves every environment on the same repository to a reconnected account', function () {
    fakeTwoGithubAccounts();
    $reconnected = $this->acme->replicate(['uuid'])->fill(['name' => 'acme-again']);
    $reconnected->uuid = (string) str()->uuid();
    $reconnected->save();
    OdooGit::attachExisting($this->project, $this->acme, 'acme/odoo', 11, ['main', 'rh'], $this->production, 'main');
    OdooGit::attachExisting($this->project, $this->acme, 'acme/odoo', 11, ['main', 'rh'], $this->staging, 'rh');

    expect(OdooGit::useAccountForEnvironment($this->production->fresh(), $reconnected, $this->user->id))->toBeTrue()
        ->and(OdooGit::environmentGithubApp($this->staging->fresh())->id)->toBe($reconnected->id)
        ->and((int) $this->project->odooProfile->fresh()->github_app_id)->toBe($reconnected->id);
});

it('lets an unlinked environment pick its own account', function () {
    $this->project->odooProfile->update(['github_app_id' => $this->acme->id, 'git_repository' => 'acme/odoo', 'repository_id' => 11]);

    expect(OdooGit::useAccountForEnvironment($this->staging, $this->hr, $this->user->id))->toBeTrue()
        ->and(OdooGit::environmentGithubApp($this->staging->fresh())->id)->toBe($this->hr->id)
        ->and((int) $this->project->odooProfile->fresh()->github_app_id)->toBe($this->acme->id);
});

it('changes the account from the environment panel and offers a repository when it cannot read the current one', function () {
    fakeTwoGithubAccounts();
    $service = odooServiceFor($this->staging, $this->team, $this->key);
    $this->project->odooProfile->update(['github_app_id' => $this->acme->id, 'git_repository' => 'acme/odoo', 'repository_id' => 11]);
    OdooEnvironmentBranch::query()->create([
        'environment_id' => $this->staging->id, 'git_branch' => 'rh', 'service_id' => $service->id,
        'git_repository' => 'hr-team/hr', 'repository_id' => 22, 'github_app_id' => $this->acme->id,
    ]);
    $component = new Configuration;
    $component->project = $this->project->fresh();
    $component->environment = $this->staging->fresh();
    $component->service = $service->fresh();

    $component->useOdooGithubAccount($this->hr->id);
    expect($component->odooAccountChanged)->toBeFalse()
        ->and($component->odooGithubAppId)->toBe($this->hr->id)
        ->and($component->odooRepositoryId)->toBe(22)
        ->and($component->odooGithubLogin)->toBe('hr-team');

    $component->useOdooGithubAccount($this->acme->id);
    expect($component->odooAccountChanged)->toBeTrue()
        ->and($component->odooGithubAppId)->toBe($this->acme->id)
        ->and(collect($component->odooRepositories)->pluck('full_name')->all())->toBe(['acme/odoo'])
        ->and(OdooGit::environmentGithubApp($this->staging->fresh())->id)->toBe($this->hr->id);
});

it('invites collaborators to the repository of the environment', function () {
    fakeTwoGithubAccounts();
    OdooGit::attachExisting($this->project, $this->acme, 'acme/odoo', 11, ['main'], $this->production, 'main');
    OdooGit::attachExisting($this->project, $this->hr, 'hr-team/hr', 22, ['rh'], $this->staging, 'rh');

    OdooGit::inviteGithubLogin($this->staging->fresh(), 'octocat');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && str_contains($request->url(), '/repos/hr-team/hr/collaborators/octocat')
        && $request->hasHeader('Authorization', 'Bearer token-222'));
});

it('reaches each repository of the team with its own account', function () {
    OdooGit::attachExisting($this->project, $this->acme, 'acme/odoo', 11, ['main'], $this->production, 'main');
    OdooGit::attachExisting($this->project, $this->hr, 'hr-team/hr', 22, ['rh'], $this->staging, 'rh');

    $repositories = app(OdooRepositoryAccess::class)->repositories($this->team->id);

    expect($repositories->get('acme/odoo')->id)->toBe($this->acme->id)
        ->and($repositories->get('hr-team/hr')->id)->toBe($this->hr->id);
});

it('does not merge branches of different repositories when syncing staging', function () {
    OdooGit::attachExisting($this->project, $this->acme, 'acme/odoo', 11, ['main'], $this->production, 'main');
    OdooGit::attachExisting($this->project, $this->hr, 'hr-team/hr', 22, ['rh'], $this->staging, 'rh');

    expect(fn () => (new SyncStagingBranchJob($this->staging->id))->handle())
        ->toThrow(RuntimeException::class, 'different repositories');
});

it('pins the current account on environments with their own repository when migrating', function () {
    $this->project->odooProfile->update(['github_app_id' => $this->acme->id, 'git_repository' => 'acme/odoo']);
    OdooEnvironmentBranch::query()->create(['environment_id' => $this->production->id, 'git_branch' => 'main']);
    OdooEnvironmentBranch::query()->create(['environment_id' => $this->staging->id, 'git_branch' => 'rh', 'git_repository' => 'hr-team/hr']);

    $migration = require database_path('migrations/2026_12_28_100000_add_github_app_id_to_odoo_environment_branches_table.php');
    $migration->down();
    $migration->up();

    expect(DB::table('odoo_environment_branches')->where('environment_id', $this->staging->id)->value('github_app_id'))->toBe($this->acme->id)
        ->and(DB::table('odoo_environment_branches')->where('environment_id', $this->production->id)->value('github_app_id'))->toBeNull();
});
