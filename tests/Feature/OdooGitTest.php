<?php

use App\Actions\CoolifyTask\RunRemoteProcess;
use App\Actions\Service\StartService;
use App\Enums\ProcessStatus;
use App\Jobs\DeleteResourceJob;
use App\Jobs\LaunchOdooProjectJob;
use App\Jobs\RestartOdooBranchJob;
use App\Jobs\SyncOdooAddonsJob;
use App\Livewire\Project\AddEmpty;
use App\Livewire\Project\DeleteEnvironment;
use App\Livewire\Project\Edit;
use App\Livewire\Project\EnvironmentKeys;
use App\Livewire\Project\Service\Domains;
use App\Livewire\Project\Service\Heading;
use App\Livewire\Project\Show;
use App\Livewire\Settings\Odoo;
use App\Models\Application;
use App\Models\GithubApp;
use App\Models\GpshNotice;
use App\Models\GpshOwnerModule;
use App\Models\InstanceSettings;
use App\Models\LocalPersistentVolume;
use App\Models\OdooEnvironmentBranch;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\ServiceDatabase;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use App\Support\EnvironmentKeys as EnvironmentKeysCatalog;
use App\Support\OdooGit;
use App\Support\OdooJupyter;
use App\Support\OdooMonitor;
use App\View\Components\Services\Links;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Lorisleiva\Actions\Decorators\JobDecorator;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpKernel\Exception\HttpException;

function assertStartServiceDispatched(int $times = 1): void
{
    $count = Bus::dispatched(JobDecorator::class, fn (JobDecorator $job): bool => $job->decorates(StartService::class))->count();
    expect($count)->toBe($times);
}

function assertStartServiceNotDispatched(): void
{
    assertStartServiceDispatched(0);
}

/**
 * Launching without any server of the client's own is only possible for the
 * platform owner (who launches on the GetCloud server).
 */
function actAsOdooGitPlatformOwner(): void
{
    $rootTeam = Team::find(0);
    if (! $rootTeam instanceof Team) {
        $rootTeam = Team::factory()->make(['name' => 'Root platform']);
        $rootTeam->id = 0;
        $rootTeam->save();
    }
    test()->user->teams()->syncWithoutDetaching([$rootTeam->id => ['role' => 'owner']]);
    test()->user->unsetRelation('teams');
    test()->actingAs(test()->user->fresh(['teams']));
    session(['currentTeam' => test()->team]);
}

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create([
        'id' => 0,
    ]));
    seedOdooComposeVersions();

    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->project->enableOdoo('20', 3, false);
    $this->project->createNextStagingEnvironment();
    $this->project->createNextStagingEnvironment();

    $this->githubApp = GithubApp::create([
        'name' => 'Acme GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 456,
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);
});

it('shows a client team in the owner jupyter even when its server is not the instance', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id]);
    $client = Team::factory()->create(['name' => 'Cliente 1']);
    $project = Project::factory()->create(['team_id' => $client->id]);
    $environment = $project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'server_id' => $server->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $application = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
    ]);
    LocalPersistentVolume::create([
        'name' => 'client_odoo-extra-addons',
        'mount_path' => '/mnt/extra-addons',
        'resource_id' => $application->id,
        'resource_type' => $application->getMorphClass(),
    ]);

    $row = collect(OdooJupyter::ownerInstances())->firstWhere('team', 'Cliente 1');

    expect($row)->not->toBeNull()
        ->and($row['custom'])->toBe('client_odoo-extra-addons')
        ->and($row['custom_fallback'])->toBe($service->uuid.'_odoo-extra-addons')
        ->and($row['image'])->toBe('odoo:20')
        ->and($row['project'])->toBe($project->name)
        ->and((string) $row['server_id'])->toBe((string) $server->id)
        ->and(OdooJupyter::prepareOwnerInstances([$row], [])[0]['custom_bind'])
        ->toBe('/data/coolify/gpsh-owner-jupyter/clients/cliente-1/'.Str::slug($project->name).'/production/custom');
});

it('stores each github branch without renaming production or staging', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    $otherStaging = $this->project->environments()->where('name', 'staging-2')->first();

    OdooGit::assign(
        $this->project,
        $this->githubApp,
        'acme/odoo',
        99,
        ['main', 'develop', 'feature/nueva-facturacion'],
        [
            $production->id => 'main',
            $staging->id => 'develop',
            $otherStaging->id => 'feature/nueva-facturacion',
        ],
    );

    expect($production->fresh()->name)->toBe('production')
        ->and($staging->fresh()->name)->toBe('staging-1')
        ->and($otherStaging->fresh()->name)->toBe('staging-2')
        ->and($production->fresh()->odooBranch->git_branch)->toBe('main')
        ->and($staging->fresh()->odooBranch->git_branch)->toBe('develop')
        ->and($otherStaging->fresh()->odooBranch->git_branch)->toBe('feature/nueva-facturacion')
        ->and($this->project->odooProfile->fresh()->git_repository)->toBe('acme/odoo')
        ->and(Application::query()->count())->toBe(0);
});

it('rejects a branch name that is not the github branch', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    $otherStaging = $this->project->environments()->where('name', 'staging-2')->first();

    expect(fn () => OdooGit::assign(
        $this->project,
        $this->githubApp,
        'acme/odoo',
        99,
        ['main', 'develop'],
        [
            $production->id => 'produccion',
            $staging->id => 'develop',
            $otherStaging->id => 'main',
        ],
    ))->toThrow(InvalidArgumentException::class);

    expect($production->fresh()->name)->toBe('production')
        ->and(OdooEnvironmentBranch::query()->count())->toBe(0)
        ->and($this->project->odooProfile->fresh()->git_repository)->toBeNull();
});

it('rejects using the same github branch on two environments', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    $otherStaging = $this->project->environments()->where('name', 'staging-2')->first();

    expect(fn () => OdooGit::assign(
        $this->project,
        $this->githubApp,
        'acme/odoo',
        99,
        ['main', 'develop'],
        [
            $production->id => 'main',
            $staging->id => 'develop',
            $otherStaging->id => 'develop',
        ],
    ))->toThrow(InvalidArgumentException::class);
});

it('does not let a member save github branches', function () {
    $member = User::factory()->create();
    $member->teams()->attach($this->team, ['role' => 'member']);
    $this->actingAs($member);
    session(['currentTeam' => $this->team]);

    Livewire::test(Edit::class, ['project_uuid' => $this->project->uuid])
        ->set('odooGithubAppId', $this->githubApp->id)
        ->set('odooRepositoryId', 99)
        ->call('saveOdooGit')
        ->assertDispatched('error');

    expect(OdooEnvironmentBranch::query()->count())->toBe(0)
        ->and(Application::query()->count())->toBe(0);
});

it('points project settings github management to the odoo service panel', function () {
    Livewire::test(Edit::class, ['project_uuid' => $this->project->uuid])
        ->assertSee(__('Connect the account, choose a repository, and invite collaborators from the Odoo service → GitHub panel. GitHub applies only to Odoo, not to other catalog services.'))
        ->assertSee(__('Launch environment'))
        ->assertSee(__('JupyterLab'))
        ->assertDontSee(__('Connect GitHub'));
});

it('reuses the github account that already has a key and a webhook', function () {
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'odoo-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->githubApp->update([
        'private_key_id' => $keyId,
        'webhook_secret' => 'odoo-hook',
    ]);

    Livewire::test(Edit::class, ['project_uuid' => $this->project->uuid])
        ->assertSet('odooGithubConnected', true)
        ->assertSet('odooGithubAppId', $this->githubApp->id)
        ->assertSee('Connected to GitHub')
        ->assertSee('The first launch creates the GitHub repository. The branch name is the environment name.')
        ->assertSee('Launch environment')
        ->assertSee('JupyterLab')
        ->assertDontSee('Connect GitHub');
});

it('marks only the matching github branch as updating when the webhook arrives', function () {
    Queue::fake();
    $this->githubApp->update(['webhook_secret' => 'odoo-hook']);
    $production = $this->project->environments()->where('name', 'production')->first();
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    $otherStaging = $this->project->environments()->where('name', 'staging-2')->first();
    OdooGit::assign(
        $this->project,
        $this->githubApp,
        'acme/odoo',
        99,
        ['main', 'develop', 'feature/nueva-facturacion'],
        [
            $production->id => 'main',
            $staging->id => 'develop',
            $otherStaging->id => 'feature/nueva-facturacion',
        ],
    );

    $payload = json_encode([
        'ref' => 'refs/heads/develop',
        'repository' => ['id' => 99],
        'after' => 'abc123',
        'commits' => [['message' => 'update addons']],
    ]);
    $response = $this->call('POST', '/webhooks/source/github/events', [], [], [], [
        'HTTP_X-GitHub-Event' => 'push',
        'HTTP_X-GitHub-Hook-Installation-Target-Id' => (string) $this->githubApp->app_id,
        'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $payload, 'odoo-hook'),
        'CONTENT_TYPE' => 'application/json',
    ], $payload);

    $response->assertOk();
    expect($response->getContent())->toContain("Odoo branch 'develop' is updating.");
    expect($staging->odooBranch->fresh()->status)->toBe('updating');
    expect($production->odooBranch->fresh()->status)->toBe('idle');
    expect($otherStaging->odooBranch->fresh()->status)->toBe('idle');
    Queue::assertPushed(SyncOdooAddonsJob::class, fn (SyncOdooAddonsJob $job): bool => $job->odooEnvironmentBranchId === $staging->odooBranch->id);
});

it('returns the branch to idle after the odoo restart finishes', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $row = OdooEnvironmentBranch::query()->create([
        'environment_id' => $production->id,
        'git_branch' => 'main',
        'status' => 'updating',
    ]);

    (new RestartOdooBranchJob($row->id))->handle();

    expect($row->fresh()->status)->toBe('idle');
});

it('keeps jupyter on when odoo starts without a repository', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $odoo = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
        'jupyter_enabled' => false,
    ]);
    $withGithub = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
        'jupyter_enabled' => false,
    ]);
    $other = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  ghost:\n    image: ghost:5\n",
        'jupyter_enabled' => false,
    ]);
    $this->project->odooProfile->update([
        'git_repository' => 'acme/with-github',
        'repository_id' => 99,
        'github_app_id' => $this->githubApp->id,
    ]);

    OdooGit::ensureLaunchAllowed($odoo);
    OdooGit::ensureLaunchAllowed($withGithub);
    OdooGit::ensureLaunchAllowed($other);

    expect($odoo->fresh()->jupyter_enabled)->toBeTrue()
        ->and($withGithub->fresh()->jupyter_enabled)->toBeTrue()
        ->and($other->fresh()->jupyter_enabled)->toBeFalse()
        ->and(file_get_contents(app_path('Livewire/Project/AddEmpty.php')))->toContain("'jupyter_enabled' => \$this->service === 'odoo'")
        ->and(file_get_contents(app_path('Support/OdooGit.php')))->toContain('function associateNewRepository')
        ->and(file_get_contents(app_path('Support/OdooGit.php')))->toContain('function pushCommands');
});

it('launches an environment without github and leaves the addon files to jupyter', function () {
    $before = $this->project->environments()->count();

    $staging = OdooGit::launchLocalEnvironment($this->project, 'staging');

    expect($staging->name)->toBe('staging-1')
        ->and($staging->odooBranch)->toBeNull()
        ->and($staging->services()->count())->toBe(0)
        ->and($this->project->environments()->count())->toBe($before)
        ->and($this->project->odooProfile->git_repository)->toBeNull()
        ->and(Application::query()->count())->toBe(0);
});

it('stops when github is rate limited instead of calling the api again', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-github-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);
    $this->project->update(['name' => 'Mi Empresa']);

    $urls = [];
    Http::fake(function ($request) use (&$urls) {
        $urls[] = $request->url();
        $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
        if (str_contains($request->url(), '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($request->url(), '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($request->url(), '/app/installations/')) {
            return Http::response([
                'account' => ['login' => 'acme', 'type' => 'Organization'],
            ], 200, $date);
        }
        if (strtoupper($request->method()) === 'POST' && str_contains($request->url(), '/orgs/acme/repos')) {
            // Vague "Rate Limit Exceeded" with remaining quota left is not a real wait-it-out limit.
            return Http::response(['message' => 'Rate Limit Exceeded'], 403, $date + [
                'X-RateLimit-Remaining' => '4980',
            ]);
        }

        return Http::response(['message' => 'unexpected'], 500, $date);
    });

    expect(fn () => OdooGit::launchEnvironment($this->project, $this->githubApp, 'production'))
        ->toThrow(RuntimeException::class, 'The hourly quota still shows');

    expect(collect($urls)->contains(fn (string $url): bool => str_contains($url, '/repos/acme/')))->toBeFalse();
});

it('only treats github secondary limits as wait-and-retry', function () {
    Http::fake([
        'https://api.github.com/primary' => Http::response(['message' => 'API rate limit exceeded'], 403, [
            'X-RateLimit-Remaining' => '0',
        ]),
        'https://api.github.com/vague' => Http::response(['message' => 'Rate Limit Exceeded'], 403, [
            'X-RateLimit-Remaining' => '4000',
        ]),
        'https://api.github.com/secondary' => Http::response(['message' => 'You have exceeded a secondary rate limit.'], 403, [
            'Retry-After' => '30',
            'X-RateLimit-Remaining' => '4000',
        ]),
    ]);

    expect(githubIsPrimaryRateLimit(Http::get('https://api.github.com/primary')))->toBeTrue()
        ->and(githubIsSecondaryRateLimit(Http::get('https://api.github.com/primary')))->toBeFalse()
        ->and(githubIsSecondaryRateLimit(Http::get('https://api.github.com/vague')))->toBeFalse()
        ->and(githubRateLimitPauseSeconds(Http::get('https://api.github.com/vague')))->toBeNull()
        ->and(githubIsSecondaryRateLimit(Http::get('https://api.github.com/secondary')))->toBeTrue()
        ->and(githubRateLimitPauseSeconds(Http::get('https://api.github.com/secondary')))->toBe(30);

    $vague = githubFailedRequestException([
        'status' => 403,
        'rate_limit_remaining' => '4000',
        'retry_after' => null,
        'data' => collect(['message' => 'Rate Limit Exceeded']),
    ]);
    expect($vague->getMessage())->toContain('hourly quota still shows')
        ->and($vague->getMessage())->toContain('Administration')
        ->and($vague->getMessage())->not->toContain('secondary rate limit')
        ->and($vague->getMessage())->not->toContain('GitHub said:')
        ->and($vague->getMessage())->not->toContain('Rate Limit Exceeded');

    $personal = githubFailedRequestException([
        'status' => 403,
        'rate_limit_remaining' => '12496',
        'retry_after' => null,
        'data' => collect([
            'message' => 'Rate Limit Exceeded',
            'documentation_url' => 'https://docs.github.com/rest/repos/repos#create-a-repository-for-the-authenticated-user',
        ]),
    ]);
    expect($personal->getMessage())->toContain('personal account')
        ->and($personal->getMessage())->not->toContain('Rate Limit Exceeded');
});

it('queues associate-new-repository instead of creating it inside livewire', function () {
    $source = file_get_contents(app_path('Livewire/Project/Service/Configuration.php'));
    $job = file_get_contents(app_path('Jobs/AssociateOdooGithubRepositoryJob.php'));

    expect($source)
        ->toContain('AssociateOdooGithubRepositoryJob::dispatch')
        ->toContain('queueAssociateOdooRepository')
        ->not->toContain('OdooGit::associateNewRepository($this->service')
        ->and($job)->toContain('OdooGit::attachExisting(')
        ->and($job)->toContain('existingFullName')
        ->and($job)->toContain('Must not run inside a Livewire request')
        ->and(file_exists(app_path('Jobs/AssociateOdooGithubRepositoryJob.php')))->toBeTrue();

    // associateOdooRepository itself must only queue — no sync attach/GitHub in that method body.
    expect(preg_match(
        '/function associateOdooRepository\(\): mixed\s*\{(.*?)\n    (?:private|public|protected) function /s',
        $source,
        $match
    ))->toBe(1);
    expect($match[1])
        ->toContain('queueAssociateOdooRepository')
        ->not->toContain('OdooGit::attachExisting(')
        ->not->toContain('OdooGit::branchNames(');
});

it('creates the project repository and makes each environment its own branch', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-github-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);
    $this->project->update(['name' => 'Mi Empresa']);
    $before = $this->project->environments()->count();

    Http::fake(function ($request) {
        $url = $request->url();
        $method = strtoupper($request->method());
        $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/app/installations/')) {
            return Http::response([
                'account' => ['login' => 'acme', 'type' => 'Organization'],
            ], 200, $date);
        }
        if ($method === 'POST' && str_contains($url, '/orgs/acme/repos')) {
            return Http::response([
                'id' => 99,
                'full_name' => 'acme/mi-empresa',
                'default_branch' => 'main',
            ], 201, $date);
        }
        if (str_contains($url, '/git/ref/heads/main')) {
            return Http::response(['object' => ['sha' => 'abc123']], 200, $date);
        }
        if ($method === 'POST' && str_contains($url, '/git/refs')) {
            return Http::response(['ref' => 'refs/heads/created'], 201, $date);
        }
        if (str_contains($url, '/git/ref/heads/')) {
            return Http::response(['message' => 'Not Found'], 404, $date);
        }
        if (str_contains($url, '/repos/acme/')) {
            return Http::response([
                'id' => 99,
                'full_name' => 'acme/mi-empresa',
                'default_branch' => 'main',
            ], 200, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    $staging = OdooGit::launchEnvironment($this->project, $this->githubApp, 'staging');

    expect(OdooGit::repositoryName($this->project))->toBe('mi-empresa')
        ->and($staging->name)->toBe('staging-1')
        ->and($staging->fresh()->odooBranch->git_branch)->toBe('staging-1')
        ->and($staging->services()->count())->toBe(0)
        ->and($this->project->environments()->count())->toBe($before)
        ->and($this->project->odooProfile->fresh()->git_repository)->toBe('acme/mi-empresa')
        ->and(Application::query()->count())->toBe(0);

    $production = OdooGit::launchEnvironment($this->project, $this->githubApp, 'production');
    $secondStaging = OdooGit::launchEnvironment($this->project, $this->githubApp, 'staging');

    expect($production->name)->toBe('production')
        ->and($production->fresh()->odooBranch->git_branch)->toBe('main')
        ->and($secondStaging->name)->toBe('staging-2')
        ->and($secondStaging->fresh()->odooBranch->git_branch)->toBe('staging-2')
        ->and($this->project->environments()->count())->toBe($before);

    $created = Http::recorded(
        fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/orgs/acme/repos')
    );
    expect($created)->toHaveCount(1)
        ->and($created[0][0]->data()['name'])->toBe('mi-empresa');
});

it('creates the repository from the launch job and leaves the button request', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-github-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);
    $this->project->update(['name' => 'Odoo']);
    $environment = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'server_id' => null,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);

    Http::fake(function ($request) {
        $url = $request->url();
        $method = strtoupper($request->method());
        $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/app/installations/')) {
            return Http::response([
                'account' => ['login' => 'acme', 'type' => 'Organization'],
            ], 200, $date);
        }
        if ($method === 'POST' && str_contains($url, '/orgs/acme/repos')) {
            return Http::response([
                'id' => 99,
                'full_name' => 'acme/odoo',
                'default_branch' => 'main',
            ], 201, $date);
        }
        if (str_contains($url, '/repos/acme/')) {
            return Http::response([
                'id' => 99,
                'full_name' => 'acme/odoo',
                'default_branch' => 'main',
            ], 200, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    $job = new LaunchOdooProjectJob($service->id, 'launch-odoo-test', $this->user->id, $this->githubApp->id, true);
    $job->handle();

    expect($this->project->odooProfile->fresh()->git_repository)->toBe('acme/odoo')
        ->and(Cache::get('launch-odoo-test')['error'])->toBe('No server is available for this Odoo service.');
});

it('exposes installation account type for the github panel', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-github-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'installation_id' => '42',
        'app_id' => '99',
        'webhook_secret' => 'odoo-hook',
    ]);
    Http::fake([
        'https://api.github.com/app/installations/42' => Http::response([
            'account' => ['login' => 'arielmim97', 'type' => 'User'],
        ], 200),
    ]);

    expect(OdooGit::installationAccount($this->githubApp))
        ->toBe(['login' => 'arielmim97', 'type' => 'User'])
        ->and(OdooGit::cannotAutoCreateOnPersonalAccountMessage())->toContain('personal account');
});

it('refuses to auto-create a repository on a personal github account', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-github-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);
    $this->project->update(['name' => 'Odoo']);
    $urls = [];
    Http::fake(function ($request) use (&$urls) {
        $urls[] = $request->url();
        $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
        if (str_contains($request->url(), '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($request->url(), '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($request->url(), '/app/installations/')) {
            return Http::response([
                'account' => ['login' => 'arielmim97', 'type' => 'User'],
            ], 200, $date);
        }

        return Http::response(['message' => 'unexpected'], 500, $date);
    });

    expect(fn () => OdooGit::launchEnvironment($this->project, $this->githubApp, 'production'))
        ->toThrow(RuntimeException::class, 'personal account');

    expect(collect($urls)->contains(fn (string $url): bool => str_contains($url, '/user/repos') || str_contains($url, '/orgs/')))
        ->toBeFalse();
});

it('waits out a secondary github limit and still creates the repository', function () {
    Http::fake([
        'https://api.github.com/limit' => Http::response(['message' => 'API rate limit exceeded'], 403, [
            'X-RateLimit-Remaining' => '0',
        ]),
        'https://api.github.com/secondary' => Http::response(['message' => 'You have exceeded a secondary rate limit.'], 403, [
            'Retry-After' => '30',
            'X-RateLimit-Remaining' => '4000',
        ]),
    ]);
    expect(githubRateLimitPauseSeconds(Http::get('https://api.github.com/limit')))->toBeNull()
        ->and(githubRateLimitPauseSeconds(Http::get('https://api.github.com/secondary')))->toBe(30);

    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-github-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);
    $this->project->update(['name' => 'Odoo']);
    $environment = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'server_id' => null,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $posts = 0;
    $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
    Http::fake(function ($request) use (&$posts, $date) {
        $url = $request->url();
        $method = strtoupper($request->method());
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/app/installations/')) {
            return Http::response([
                'account' => ['login' => 'acme', 'type' => 'Organization'],
            ], 200, $date);
        }
        if ($method === 'POST' && str_contains($url, '/orgs/acme/repos')) {
            $posts++;
            if ($posts === 1) {
                return Http::response(['message' => 'You have exceeded a secondary rate limit.'], 403, [
                    'Retry-After' => '30',
                    'X-RateLimit-Remaining' => '4000',
                    'Date' => $date['Date'],
                ]);
            }

            return Http::response([
                'id' => 99,
                'full_name' => 'acme/odoo',
                'default_branch' => 'main',
            ], 201, $date);
        }
        if (str_contains($url, '/repos/acme/')) {
            return Http::response([
                'id' => 99,
                'full_name' => 'acme/odoo',
                'default_branch' => 'main',
            ], 200, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    (new LaunchOdooProjectJob($service->id, 'launch-odoo-retry', $this->user->id, $this->githubApp->id, true))->handle();

    expect($posts)->toBe(2)
        ->and($this->project->odooProfile->fresh()->git_repository)->toBe('acme/odoo')
        ->and(Cache::get('launch-odoo-retry')['error'])->toBe('No server is available for this Odoo service.');
});

it('opens jupyter outside the platform and keeps odoo logs on the panel', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $odoo = Service::factory()->create([
        'environment_id' => $environment->id,
        'jupyter_enabled' => true,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create([
        'uuid' => (string) Str::uuid(),
        'service_id' => $odoo->id,
        'name' => 'jupyter',
        'human_name' => 'Jupyter',
        'image' => 'jupyter/datascience-notebook:latest',
        'fqdn' => 'https://jupyter.example.test',
    ]);
    $odoo->environment_variables()->create([
        'key' => 'SERVICE_PASSWORD_JUPYTER',
        'value' => 'labtoken',
        'is_preview' => false,
    ]);

    Livewire::test(Heading::class, [
        'service' => $odoo,
        'parameters' => [],
        'query' => [],
    ])->assertSee('Open Jupyter')
        ->assertSee('https://jupyter.example.test?token=labtoken')
        ->assertSee('Logs')
        ->assertDontSee('Owner Jupyter')
        ->assertDontSee('Open service links')
        ->assertDontSee('The latest configuration has not been applied');

    expect(file_get_contents(resource_path('views/livewire/project/service/heading.blade.php')))
        ->toContain('name="external-link"')
        ->toContain("{{ __('Open Jupyter') }}")
        ->toContain("{{ __('Logs') }}");
});

it('shows owner jupyter only to the platform owner, not to root admins or clients', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $odoo = Service::factory()->create([
        'environment_id' => $environment->id,
        'jupyter_enabled' => true,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create([
        'service_id' => $odoo->id,
        'name' => 'jupyterowner',
        'human_name' => 'Owner Jupyter',
        'image' => 'jupyter/datascience-notebook:latest',
        'fqdn' => 'https://jupyterowner.example.test',
    ]);
    $odoo->environment_variables()->create([
        'key' => 'SERVICE_PASSWORD_JUPYTEROWNER',
        'value' => 'ownertoken',
        'is_preview' => false,
    ]);

    Livewire::test(Heading::class, [
        'service' => $odoo,
        'parameters' => [],
        'query' => [],
    ])->assertDontSee('Owner Jupyter');

    $rootTeam = Team::factory()->make(['name' => 'Root jupyter']);
    $rootTeam->id = 0;
    $rootTeam->save();
    $this->user->teams()->attach($rootTeam->id, ['role' => 'admin']);
    $this->actingAs($this->user->fresh());

    Livewire::test(Heading::class, [
        'service' => $odoo->fresh(),
        'parameters' => [],
        'query' => [],
    ])->assertDontSee(route('gpsh.owner-jupyter'));

    $this->user->teams()->updateExistingPivot($rootTeam->id, ['role' => 'owner']);
    $this->actingAs($this->user->fresh());

    Livewire::test(Heading::class, [
        'service' => $odoo->fresh(),
        'parameters' => [],
        'query' => [],
    ])->assertSee('Owner Jupyter')
        ->assertSee(route('gpsh.owner-jupyter'))
        ->assertDontSee('https://jupyterowner.example.test?token=ownertoken');
});

it('opens grafana for the odoo and postgresql containers only', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'jupyter',
        'human_name' => 'Jupyter',
        'image' => 'jupyter/datascience-notebook:latest',
    ]);
    ServiceDatabase::create([
        'service_id' => $service->id,
        'name' => 'postgresql',
        'human_name' => 'PostgreSQL',
        'image' => 'postgres:16-alpine',
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'monitor',
        'human_name' => 'Monitor',
        'image' => 'grafana/grafana-oss',
        'fqdn' => 'https://monitor.example.test',
    ]);

    $expected = OdooMonitor::urlFor($service->fresh());

    Livewire::test(Heading::class, [
        'service' => $service->fresh(),
        'parameters' => [],
        'query' => [],
    ])->assertSee($expected)
        ->assertDontSee('jupyter-'.$service->uuid);
});

it('removes the separate beszel containers from the service list', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'beszelagent',
        'human_name' => 'Beszelagent',
        'image' => 'henrygd/beszel-agent:latest',
    ]);

    OdooMonitor::forgetExtraApplications($service, ['odoo', 'monitor']);

    $names = $service->applications()->pluck('name')->all();

    expect($names)->toContain('odoo')
        ->and($names)->not->toContain('beszelagent');
});

it('shows editor, monitor, and odoo log icons on the project environments', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'jupyter_enabled' => true,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'jupyter',
        'human_name' => 'Jupyter',
        'image' => 'jupyter/datascience-notebook:latest',
        'fqdn' => 'https://jupyter.example.test',
    ]);
    ServiceDatabase::create([
        'service_id' => $service->id,
        'name' => 'postgresql',
        'human_name' => 'PostgreSQL',
        'image' => 'postgres:16-alpine',
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'monitor',
        'human_name' => 'Monitor',
        'image' => 'grafana/grafana-oss',
        'fqdn' => 'https://monitor.example.test',
    ]);
    $service->environment_variables()->create([
        'key' => 'SERVICE_PASSWORD_JUPYTER',
        'value' => 'labtoken',
        'is_preview' => false,
    ]);

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->assertSee('jupyter.example.test?token=labtoken')
        ->assertSee('/service/'.$service->uuid.'/resources')
        ->assertSee('only=odoo')
        ->assertSee('Editor')
        ->assertSee('Resources')
        ->assertSee('Logs')
        ->assertSee('Terminal')
        ->assertSee('shell=odoo')
        ->assertDontSee('Owner Jupyter');

    expect(file_get_contents(resource_path('views/livewire/project/show.blade.php')))
        ->toContain('environment-shortcuts')
        ->toContain('mt-auto flex flex-col gap-2 pt-4')
        ->toContain('environment.odoo ? environment.environmentHref : environment.href')
        ->and(substr_count(file_get_contents(resource_path('views/livewire/project/show.blade.php')), 'environment-shortcuts'))->toBe(2)
        ->and(file_get_contents(resource_path('views/livewire/project/environment-shortcuts.blade.php')))
        ->toContain('group-hover/tool')
        ->toContain("{{ __('Editor') }}")
        ->toContain("{{ __('Monitor') }}")
        ->toContain("{{ __('Logs') }}")
        ->toContain('name="code"')
        ->toContain('name="dashboard"')
        ->toContain('name="file-content"')
        ->toContain('M6.75 8.25 10.75 12 6.75 15.75');
});

it('lets the instance owner add a module that the next start links read-only', function () {
    $rootTeam = Team::factory()->make(['name' => 'Root modules']);
    $rootTeam->id = 0;
    $rootTeam->save();
    $this->user->teams()->attach($rootTeam->id, ['role' => 'owner']);
    $this->actingAs($this->user->fresh());

    Livewire::test(Odoo::class)
        ->set('moduleName', 'sale_owner')
        ->call('addModule');

    expect(GpshOwnerModule::names())->toBe(['sale_owner']);

    $command = OdooJupyter::launchCommand('mi_empresa_production', '', '', '', GpshOwnerModule::names());

    expect($command)->toContain('/usr/lib/python3/dist-packages/odoo/addons')
        ->and($command)->not->toContain('ln -sfn');

    Livewire::test(Odoo::class)
        ->call('removeModule', 'sale_owner');

    expect(GpshOwnerModule::names())->toBe([]);
});

it('saves the owner repository branch without restarting odoo', function () {
    Bus::fake();
    $rootTeam = Team::factory()->make(['name' => 'Root house']);
    $rootTeam->id = 0;
    $rootTeam->save();
    $this->user->teams()->attach($rootTeam->id, ['role' => 'owner']);
    $this->actingAs($this->user->fresh());

    Livewire::test(Odoo::class)
        ->set('ownerRepository', 'https://github.com/acme/house_addons.git')
        ->set('ownerBranch', '19.0')
        ->call('saveOwnerRepository')
        ->assertDispatched('success');

    $settings = instanceSettings()->fresh();
    expect($settings->odoo_owner_repository)->toBe('acme/house_addons')
        ->and($settings->odoo_owner_branch)->toBe('19.0');

    $commands = implode("\n", OdooGit::ownerRepositoryCommands(
        'https://x-access-token:secret@github.com/acme/house_addons.git',
        '19.0',
        'acme/house_addons',
    ));

    expect($commands)->toContain('/data/coolify/gpsh-owner-modules')
        ->and($commands)->toContain('19.0')
        ->and($commands)->toContain('house_addons')
        ->and($commands)->not->toContain('extra-addons');

    Bus::assertNotDispatched(StartService::class);
});

it('auto-loads owner module branches when the repository is chosen', function () {
    $rootTeam = Team::factory()->make(['name' => 'Root branches']);
    $rootTeam->id = 0;
    $rootTeam->save();
    $this->user->teams()->attach($rootTeam->id, ['role' => 'owner']);
    $this->actingAs($this->user->fresh());

    $key = PrivateKey::factory()->create(['team_id' => $rootTeam->id]);
    $app = GithubApp::create([
        'name' => 'House Branches',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 555,
        'installation_id' => 666,
        'private_key_id' => $key->id,
        'team_id' => $rootTeam->id,
        'is_public' => false,
    ]);
    instanceSettings()->update(['odoo_owner_github_app_id' => $app->id]);
    Cache::put('github-installation-token:'.$app->id, 'fake-installation-token', 3000);
    Cache::put('github-installation-account:'.$app->id, ['login' => 'house-org', 'type' => 'Organization'], 3600);

    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response([
            'total_count' => 1,
            'repositories' => [[
                'id' => 99,
                'full_name' => 'house-org/demo20',
                'name' => 'demo20',
                'owner' => ['login' => 'house-org'],
                'default_branch' => 'main',
            ]],
        ], 200),
        'https://api.github.com/repos/house-org/demo20/branches*' => Http::response([
            ['name' => 'main'],
            ['name' => '19.0'],
        ], 200),
    ]);

    Livewire::test(Odoo::class)
        ->assertDontSee(__('Load branches'))
        ->set('ownerGithubAppId', $app->id)
        ->call('loadOwnerRepositories')
        ->assertSet('ownerRepositories', ['house-org/demo20'])
        ->set('ownerRepository', 'house-org/demo20')
        ->assertSet('ownerBranches', ['main', '19.0'])
        ->assertSee(__('Search branches'))
        ->assertSet('ownerBranch', 'main');
});

it('lets the owner pick a github account for house modules independent of the profile', function () {
    $rootTeam = Team::factory()->make(['name' => 'Root github']);
    $rootTeam->id = 0;
    $rootTeam->save();
    $this->user->teams()->attach($rootTeam->id, ['role' => 'owner']);
    $this->actingAs($this->user->fresh());

    $profileKey = PrivateKey::factory()->create(['team_id' => $rootTeam->id]);
    $profileApp = GithubApp::create([
        'name' => 'Profile App',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 111,
        'installation_id' => 222,
        'private_key_id' => $profileKey->id,
        'team_id' => $rootTeam->id,
        'is_public' => false,
    ]);
    DB::table('team_user')->where('user_id', $this->user->id)->where('team_id', 0)->update([
        'github_app_id' => $profileApp->id,
    ]);

    $houseKey = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $houseApp = GithubApp::create([
        'name' => 'House Org',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 333,
        'installation_id' => 444,
        'private_key_id' => $houseKey->id,
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);

    Http::fake([
        'https://api.github.com/app/installations/*' => Http::response([
            'account' => ['login' => 'house-org', 'type' => 'Organization'],
        ], 200),
    ]);

    Livewire::test(Odoo::class)
        ->assertSee(__('GitHub account'))
        ->assertSee(__('Search GitHub accounts'))
        ->set('ownerGithubAppId', $houseApp->id)
        ->assertSet('ownerGithubAppId', $houseApp->id)
        ->assertSee('house-org')
        ->set('ownerRepository', 'house-org/addons')
        ->set('ownerBranch', 'main')
        ->call('saveOwnerRepository')
        ->assertDispatched('success');

    $settings = instanceSettings()->fresh();
    expect((int) $settings->odoo_owner_github_app_id)->toBe($houseApp->id)
        ->and((int) OdooGit::ownerGithubApp()?->id)->toBe($houseApp->id)
        ->and((int) OdooGit::ownerGithubApp()?->id)->not->toBe($profileApp->id);
});

it('merges the owner package branch into the client volume without wiping client addons', function () {
    $commands = implode("\n", OdooGit::installOwnerPackageCommands(
        'svc_odoo-extra-addons',
        'https://x-access-token:secret@github.com/acme/house_addons.git',
        '19.0',
        'acme/house_addons',
    ));

    expect($commands)->toContain('svc_odoo-extra-addons')
        ->and($commands)->toContain('19.0')
        ->and($commands)->toContain('owner-package-modules')
        ->and($commands)->toContain("clone --depth 1 --branch '\\''19.0'\\'' '\\''https://github.com/acme/house_addons.git'\\''")
        ->and($commands)->not->toContain('x-access-token:secret')
        ->and($commands)->not->toContain('find /addons -mindepth 1 -maxdepth 1 -exec rm -rf');
});

it('lets the instance owner install an owner package branch into a project volume', function () {
    Queue::fake();
    $rootTeam = Team::factory()->make(['name' => 'Root package']);
    $rootTeam->id = 0;
    $rootTeam->save();
    $this->user->teams()->attach($rootTeam->id, ['role' => 'owner']);
    $this->actingAs($this->user->fresh());

    instanceSettings()->update([
        'odoo_owner_repository' => 'acme/house_addons',
        'odoo_owner_branch' => 'main',
    ]);

    $environment = $this->project->environments()->where('name', 'production')->first();
    $odoo = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);

    OdooGit::installOwnerPackageIntoService($odoo, '19.0');

    $branch = $environment->fresh()->odooBranch;
    expect($branch->owner_package_branch)->toBe('19.0')
        ->and($branch->service_id)->toBe($odoo->id);

    Queue::assertPushed(SyncOdooAddonsJob::class, fn (SyncOdooAddonsJob $job): bool => $job->odooEnvironmentBranchId === $branch->id);
});

it('refuses an empty owner package branch', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $odoo = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);

    expect(fn () => OdooGit::installOwnerPackageIntoService($odoo, ''))
        ->toThrow(InvalidArgumentException::class);
});

it('reapplies the owner package after the client clone on sync and start', function () {
    $sync = file_get_contents(app_path('Jobs/SyncOdooAddonsJob.php'));
    $start = file_get_contents(app_path('Actions/Service/StartService.php'));

    expect($sync)->toContain('cloneIntoService')
        ->and($sync)->toContain('reinstallOwnerPackageIntoService')
        ->and(strpos($sync, 'cloneIntoService'))->toBeLessThan(strpos($sync, 'reinstallOwnerPackageIntoService'))
        ->and(strpos($sync, 'reinstallOwnerPackageIntoService'))->toBeLessThan(strpos($sync, 'RestartOdooBranchJob'))
        ->and($start)->toContain('reinstallOwnerPackageIntoService')
        ->and(strpos($start, 'cloneIntoService'))->toBeLessThan(strpos($start, 'reinstallOwnerPackageIntoService'))
        ->and(strpos($start, '$service->parse()'))->toBeLessThan(strpos($start, 'OdooGit::useHttps'))
        ->and(strpos($start, 'OdooGit::useHttps'))->toBeLessThan(strpos($start, 'saveComposeConfigs'))
        // When useHttps changes the public FQDN, parse again so Traefik Host/ACME
        // labels match — otherwise EasyPanel keeps CN=Easypanel and answers 404.
        ->and($start)->toContain('$httpsChanged = OdooGit::useHttps')
        ->and($start)->toContain('if ($httpsChanged)')
        ->and(strpos($start, 'if ($httpsChanged)'))->toBeLessThan(strpos($start, 'saveComposeConfigs'))
        ->and(substr_count($start, '$service->parse()'))->toBeGreaterThanOrEqual(2);
});

it('hides the owner package panel from non-owners', function () {
    $view = file_get_contents(resource_path('views/livewire/project/service/configuration.blade.php'));
    $component = file_get_contents(app_path('Livewire/Project/Service/Configuration.php'));

    expect($view)
        ->toContain("odooPanel === 'owner-package'")
        ->toContain('isInstanceOwner()')
        ->toContain('installOwnerPackage')
        ->toContain('Owner package')
        ->and($component)->toContain('abort_unless(isInstanceOwner(), 403)');
});

it('shows getcloud.sh branding and odoo row fields without coolify chrome for clients', function () {
    $show = file_get_contents(resource_path('views/livewire/project/show.blade.php'));
    $config = file_get_contents(resource_path('views/livewire/project/service/configuration.blade.php'));
    $index = file_get_contents(resource_path('views/livewire/project/resource/index.blade.php'));
    $resourceIndex = file_get_contents(app_path('Livewire/Project/Resource/Index.php'));

    expect(product_name())->toBe('getcloud.sh')
        ->and($show)->toContain('product_name()')
        ->and($show)->not->toContain('| Coolify')
        ->and($show)->toContain('environment.domain')
        ->and($show)->toContain('environment.statusLabel')
        ->and($show)->toContain('Branch / domain')
        ->and($config)->toContain('clientOdooNav')
        ->and($config)->toContain('product_name()')
        ->and($config)->not->toContain('| Coolify')
        ->and($index)->toContain('Odoo is not installed yet')
        ->and($index)->toContain('product_name()')
        ->and($resourceIndex)->toContain('project.service.deployments')
        ->and($resourceIndex)->toContain("redirect()->route('project.service.configuration'");
});

it('does not ask for the branch or github while deploying', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $odoo = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);

    Livewire::test(Heading::class, [
        'service' => $odoo,
        'parameters' => [],
        'query' => [],
    ])->call('start')
        ->assertDispatched('error')
        ->assertDontSee('Launch environment');

    expect(GithubApp::query()->where('team_id', $this->team->id)->count())->toBe(1)
        ->and($this->project->environments()->count())->toBe(3);
});

it('associates an existing repository with one environment and keeps the others free', function () {
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    $production = $this->project->environments()->where('name', 'production')->first();

    OdooGit::attachExisting($this->project, $this->githubApp, 'acme/odoo', 99, ['main', 'develop'], $staging, 'develop');

    expect($staging->fresh()->odooBranch->git_branch)->toBe('develop')
        ->and($staging->fresh()->odooBranch->git_repository)->toBe('acme/odoo')
        ->and($this->project->odooProfile->fresh()->git_repository)->toBe('acme/odoo')
        ->and($production->fresh()->odooBranch)->toBeNull()
        ->and(Application::query()->count())->toBe(0);

    expect(fn () => OdooGit::attachExisting($this->project, $this->githubApp, 'acme/odoo', 99, ['main', 'develop'], $production, 'develop'))
        ->toThrow(InvalidArgumentException::class);
});

it('allows the same branch name on a different repository for another environment', function () {
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    $production = $this->project->environments()->where('name', 'production')->first();

    OdooGit::attachExisting($this->project, $this->githubApp, 'Arielmim97/odoogp20', 20, ['main'], $production, 'main');
    OdooGit::attachExisting($this->project, $this->githubApp, 'Arielmim97/odoogp19_demo', 19, ['main'], $staging, 'main');

    expect($production->fresh()->odooBranch->git_branch)->toBe('main')
        ->and($production->fresh()->odooBranch->git_repository)->toBe('Arielmim97/odoogp20')
        ->and($staging->fresh()->odooBranch->git_branch)->toBe('main')
        ->and($staging->fresh()->odooBranch->git_repository)->toBe('Arielmim97/odoogp19_demo')
        // First link keeps the project profile; the second env stores its own repo.
        ->and($this->project->odooProfile->fresh()->git_repository)->toBe('Arielmim97/odoogp20')
        ->and(OdooGit::branchTakenOnRepository($this->project, $staging, 'main', 'Arielmim97/odoogp19_demo'))->toBeFalse()
        ->and(OdooGit::branchTakenOnRepository($this->project, $production, 'main', 'Arielmim97/odoogp20'))->toBeFalse();
});

it('shows the repository choice on the odoo service page', function () {
    $view = file_get_contents(resource_path('views/livewire/project/service/configuration.blade.php'));

    expect($view)
        ->toContain('Create a new repository')
        ->toContain('Use an existing repository')
        ->toContain('Associate an existing repository')
        ->toContain('canCreateOdooRepository')
        ->toContain('showCreateOdooRepository')
        ->toContain('associateOdooRepository')
        ->toContain('launchWithoutGithub')
        ->toContain('Open on GitHub')
        ->toContain('needsEnvironmentGithubLink')
        ->toContain('odooGithubLinked')
        ->toContain('You only set this once')
        ->toContain('odooAccountChanged')
        ->toContain('id="odooRepositoryId"')
        ->toContain('reloadOdooRepositories')
        ->toContain('takenOdooGithubBranches')
        ->not->toContain('Change repository')
        ->not->toContain('beginChangeOdooRepository')
        ->not->toContain('Load repositories')
        ->not->toContain('Subscription Code')
        ->not->toContain('odoo-service-branch')
        ->not->toContain('Clone to staging')
        ->toContain('$project->uuid')
        ->not->toContain("request()->route('project_uuid')");
});

it('clones the repository branch into the addon volume jupyter shows', function () {
    $commands = OdooGit::cloneCommands('svc_odoo-extra-addons', 'https://example.test/acme/odoo.git', 'production');
    $script = implode("\n", $commands);

    expect($script)->toContain('git clone')
        ->and($script)->toContain('production')
        ->and($script)->toContain('svc_odoo-extra-addons')
        ->and($script)->toContain('alpine/git')
        ->and($script)->toContain('/addons')
        ->and($script)->toContain('safe.directory')
        ->and($script)->toContain('index.lock')
        ->and($script)->toContain('test -d /addons/.git')
        ->and($script)->toContain('rev-parse --verify HEAD')
        ->and($script)->toContain('gpsh-keep');
});

it('serializes addon clones and retries once after a stale index.lock', function () {
    $source = file_get_contents(app_path('Support/OdooGit.php'));

    expect($source)
        ->toContain("Cache::lock('odoo-addons-clone:'")
        ->toContain('->block(90,')
        ->toContain('LockTimeoutException')
        ->toContain("str_contains(\$e->getMessage(), 'index.lock')");
});

it('fails cloneIntoService when github is only half linked', function () {
    $environment = $this->project->environments()->where('name', 'production')->firstOrFail();
    $this->project->odooProfile?->update([
        'git_repository' => 'Arielmim97/odoogp20',
        'github_app_id' => null,
        'repository_id' => 1427635072,
    ]);
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n  postgresql:\n    image: postgres:16-alpine\n",
    ]);

    expect(fn () => OdooGit::cloneIntoService($service))
        ->toThrow(RuntimeException::class, 'GitHub is linked incompletely');
});

it('requires a non-empty addons volume after clone verification', function () {
    $source = file_get_contents(app_path('Support/OdooGit.php'));

    expect($source)
        ->toContain('assertAddonsVolumeCloned')
        ->toContain('produced no addon files')
        ->and(file_get_contents(app_path('Jobs/LaunchOdooProjectJob.php')))
        ->toContain('OdooGit::cloneIntoService($current)');
});

it('opens the working repository on github', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    OdooGit::attachExisting($this->project, $this->githubApp, 'acme/odoo', 99, ['main'], $production, 'main');

    expect($production->fresh()->name)->toBe('production')
        ->and($production->fresh()->odooBranch->git_branch)->toBe('main')
        ->and(OdooGit::repositoryUrl('acme/odoo', $production->fresh()->odooBranch->git_branch))->toBe('https://github.com/acme/odoo/tree/main')
        ->and(OdooGit::repositoryUrl('acme/odoo', 'feature/pay'))->toBe('https://github.com/acme/odoo/tree/feature/pay')
        ->and(OdooGit::repositoryUrl('not a repo', 'main'))->toBe('')
        ->and(file_get_contents(resource_path('views/livewire/project/service/configuration.blade.php')))
        ->toContain('GitHub branch :branch.')
        ->toContain('loadLinkedOdooBranches')
        ->toContain('saveLinkedOdooBranch')
        ->toContain('Cloning branch…')
        ->toContain('wire:poll.2s="refreshOdooBranchStatus"')
        ->not->toContain('{{ __(\'Change branch\') }}')
        ->not->toContain('git_branch ?: $environment->name');

    expect(file_get_contents(app_path('Livewire/Project/Service/Configuration.php')))
        ->toContain('SyncOdooAddonsJob::dispatch')
        ->toContain("'status' => 'updating'");

    expect(fn () => OdooGit::attachExisting($this->project, $this->githubApp, 'acme/odoo', 99, ['main'], $production, 'production'))
        ->toThrow(InvalidArgumentException::class, 'Use the branch name from GitHub, not the environment name.');
});

it('creates an odoo addons application so github pushes can sync', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => $key->id,
    ]);
    $destination = StandaloneDocker::factory()->create(['server_id' => $server->id]);
    $production = $this->project->environments()->where('name', 'production')->firstOrFail();
    $service = Service::create([
        'name' => 'odoo-production',
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'service_type' => 'odoo',
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n  postgresql:\n    image: postgres:16-alpine\n",
        'docker_compose' => "services:\n  odoo:\n    image: odoo:20\n  postgresql:\n    image: postgres:16-alpine\n",
        'jupyter_enabled' => true,
    ]);

    OdooGit::attachExisting($this->project, $this->githubApp, 'Arielmim97/odoogp20', 1427635072, ['main'], $production, 'main');

    $application = Application::query()->where('is_odoo_addons', true)->first();
    expect($application)->not->toBeNull()
        ->and($application->git_repository)->toBe('Arielmim97/odoogp20')
        ->and($application->git_branch)->toBe('main')
        ->and($application->repository_project_id)->toBe(1427635072)
        ->and($production->fresh()->odooBranch->addons_application_id)->toBe($application->id)
        ->and($production->fresh()->odooBranch->service_id)->toBe($service->id);

    Queue::fake();
    expect(OdooGit::queueBranchUpdate($this->githubApp, 1427635072, 'main'))->toBe(1);
    Queue::assertPushed(SyncOdooAddonsJob::class);
});

it('queues a github push for an environment that tracks its own repository', function () {
    $production = $this->project->environments()->where('name', 'production')->firstOrFail();
    $staging = $this->project->environments()->where('name', '!=', 'production')->firstOrFail();
    $this->project->odooProfile->update([
        'github_app_id' => $this->githubApp->id,
        'repository_id' => 1427635072,
        'git_repository' => 'Arielmim97/odoogp20',
    ]);
    OdooEnvironmentBranch::query()->updateOrCreate(['environment_id' => $production->id], ['git_branch' => 'main']);
    OdooEnvironmentBranch::query()->updateOrCreate(['environment_id' => $staging->id], [
        'git_branch' => 'main',
        'git_repository' => 'Arielmim97/odoogp19_demo',
        'repository_id' => 555,
    ]);

    Queue::fake();

    expect(OdooGit::queueBranchUpdate($this->githubApp, 555, 'main'))->toBe(1)
        ->and($staging->fresh()->odooBranch->status)->toBe('updating')
        ->and($production->fresh()->odooBranch->status)->not->toBe('updating');

    expect(OdooGit::queueBranchUpdate($this->githubApp, 1427635072, 'main'))->toBe(1)
        ->and($production->fresh()->odooBranch->status)->toBe('updating');
    Queue::assertPushed(SyncOdooAddonsJob::class, 2);
});

it('queues a github push sent by another github app of the same team', function () {
    $production = $this->project->environments()->where('name', 'production')->firstOrFail();
    $reconnected = GithubApp::create([
        'name' => 'Reconnected GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 789,
        'installation_id' => 999,
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);
    $this->project->odooProfile->update([
        'github_app_id' => $reconnected->id,
        'repository_id' => 1427635072,
        'git_repository' => 'Arielmim97/odoogp20',
    ]);
    OdooEnvironmentBranch::query()->updateOrCreate(['environment_id' => $production->id], ['git_branch' => 'main']);

    $otherTeamApp = GithubApp::create([
        'name' => 'Other team GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 321,
        'installation_id' => 654,
        'team_id' => Team::factory()->create()->id,
        'is_public' => false,
    ]);

    Queue::fake();

    expect(OdooGit::queueBranchUpdate($otherTeamApp, 1427635072, 'main'))->toBe(0);
    Queue::assertNothingPushed();

    expect(OdooGit::queueBranchUpdate($this->githubApp, 1427635072, 'main'))->toBe(1);
    Queue::assertPushed(SyncOdooAddonsJob::class, 1);
});

it('lets an admin change the github account and keeps members out', function () {
    $admin = User::factory()->create();
    $admin->teams()->attach($this->team, ['role' => 'admin']);
    $this->actingAs($admin);
    session(['currentTeam' => $this->team]);

    expect(OdooGit::beginConnect($this->project)->team_id)->toBe($this->team->id);

    $member = User::factory()->create();
    $member->teams()->attach($this->team, ['role' => 'member']);
    $this->actingAs($member);

    expect(fn () => OdooGit::beginConnect($this->project))->toThrow(HttpException::class);
});

it('starts a new odoo project in stages and reuses an installed github app', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-installed-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update(['private_key_id' => $privateKey->id, 'webhook_secret' => null]);

    expect(OdooGit::configuredAppName())->toBe('gpsh1')
        ->and(OdooGit::installedApp($this->team->id, $this->user->id)?->is($this->githubApp))->toBeTrue()
        ->and(file_get_contents(app_path('Jobs/LaunchOdooProjectJob.php')))->toContain('StartService::run')
        ->and(file_get_contents(resource_path('views/livewire/project/add-empty.blade.php')))->toContain('serverId')
        ->and(file_get_contents(resource_path('views/livewire/project/add-empty.blade.php')))->toContain('Search the catalog')
        ->and(file_get_contents(resource_path('views/livewire/project/add-empty.blade.php')))->toContain("service === 'odoo'")
        ->and(file_get_contents(resource_path('views/livewire/settings/github.blade.php')))->toContain('github_app_icon');
});

it('creates the odoo service after github repositories are installed', function () {
    $server = Server::factory()->create(['team_id' => $this->team->id]);
    StandaloneDocker::factory()->create(['server_id' => $server->id]);
    $environment = $this->project->environments()->where('name', 'production')->first();

    $response = $this->get(route('project.resource.index', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $environment->uuid,
        'launch' => 'choose',
    ]));

    $service = Service::query()->where('environment_id', $environment->id)->where('service_type', 'odoo')->first();
    expect($service)->not->toBeNull()
        ->and($service->server_id)->toBe($server->id);
    $response->assertRedirect(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $environment->uuid,
        'service_uuid' => $service->uuid,
        'launch' => 'choose',
    ]));
});

it('asks for a server before a project when the coolify host is not allowed', function () {
    $admin = User::factory()->create();
    $admin->teams()->attach($this->team, ['role' => 'admin']);
    $this->actingAs($admin);
    session(['currentTeam' => $this->team]);

    Livewire::test(AddEmpty::class)
        ->assertSee('Do you want to create a server?')
        ->assertDontSee('Launch on the server where GPSH is installed')
        ->set('name', 'Sin servidor')
        ->set('service', 'odoo')
        ->call('submit');

    expect(Project::query()->where('name', 'Sin servidor')->exists())->toBeFalse();
});

it('never offers the GetCloud server to a client admin, even with the legacy flag', function () {
    $instanceTeam = Team::factory()->create();
    $key = PrivateKey::factory()->create(['team_id' => $instanceTeam->id]);
    Server::unguarded(fn () => Server::query()->forceCreate([
        'id' => 0,
        'name' => 'localhost',
        'ip' => '127.0.0.1',
        'user' => 'root',
        'port' => 22,
        'team_id' => $instanceTeam->id,
        'private_key_id' => $key->id,
    ]));
    $admin = User::factory()->create();
    $admin->teams()->attach($this->team, [
        'role' => 'admin',
        'can_launch_on_instance_server' => true,
        'can_add_servers' => true,
    ]);
    $this->actingAs($admin);
    session(['currentTeam' => $this->team]);

    Livewire::test(AddEmpty::class)
        ->assertDontSee('Launch on the server where GPSH is installed')
        ->assertSee('Create a new server');
});

it('returns from github to the project so the repository can be chosen', function () {
    session([
        'from' => [
            'odoo' => true,
            'back' => 'project.service.configuration',
            'source_id' => 4,
            'parameters' => [
                'project_uuid' => 'project-uuid',
                'environment_uuid' => 'environment-uuid',
                'service_uuid' => 'service-uuid',
            ],
        ],
    ]);

    $response = OdooGit::resumeLaunchRedirect();

    expect(session('from'))->toBeNull()
        ->and($response->getTargetUrl())->toContain('launch=choose')
        ->and($response->getTargetUrl())->toContain('service-uuid');
});

it('reuses the github app of this team and gives another team its own', function () {
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'odoo-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->githubApp->update(['private_key_id' => $keyId]);
    GithubApp::create([
        'name' => 'shared',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 111,
        'installation_id' => 222,
        'private_key_id' => $keyId,
        'team_id' => 0,
        'is_public' => false,
        'is_system_wide' => true,
    ]);
    $other = Team::factory()->create();
    $this->user->teams()->attach($other, ['role' => 'owner']);
    $this->user->unsetRelation('teams');
    $project = Project::factory()->create(['team_id' => $other->id]);
    $project->enableOdoo('20');
    $before = GithubApp::query()->count();

    expect(OdooGit::userApp((int) $other->id, $this->user->id))->toBeNull();

    $app = OdooGit::beginConnect($project);

    expect($app->is($this->githubApp))->toBeFalse()
        ->and((int) $app->team_id)->toBe((int) $other->id)
        ->and(GithubApp::query()->count())->toBe($before + 1)
        ->and(OdooGit::beginConnect($project)->is($app))->toBeTrue()
        ->and(GithubApp::query()->count())->toBe($before + 1)
        ->and(OdooGit::userApp((int) $this->team->id, $this->user->id)?->is($this->githubApp))->toBeTrue();
});

it('names a new github app after the product and keeps it on the user', function () {
    $app = OdooGit::beginConnect($this->project);

    expect($app->name)->toBe('gpsh1')
        ->and(session('from.odoo'))->toBeTrue()
        ->and(OdooGit::beginConnect($this->project)->is($app))->toBeTrue()
        ->and(GithubApp::query()->where('team_id', $this->team->id)->where('name', 'like', 'gpsh%')->count())->toBe(1);

    OdooGit::rememberForUser($this->user->id, $this->team->id, $app);

    expect(DB::table('team_user')
        ->where('user_id', $this->user->id)
        ->where('team_id', $this->team->id)
        ->value('github_app_id'))->toBe($app->id);
});

it('keeps the current github account until github sends the member back when changing account', function () {
    OdooGit::rememberForUser($this->user->id, $this->team->id, $this->githubApp);
    $this->project->odooProfile?->update(['github_app_id' => $this->githubApp->id]);
    $before = GithubApp::query()->where('team_id', $this->team->id)->count();

    $changed = OdooGit::beginConnect($this->project, 'project.service.configuration', [
        'project_uuid' => $this->project->uuid,
    ], forceNew: true);

    $this->project->unsetRelation('odooProfile');
    $this->project->load('odooProfile');

    expect($changed->is($this->githubApp))->toBeFalse()
        ->and($changed->installation_id)->toBeNull()
        ->and(GithubApp::query()->where('team_id', $this->team->id)->count())->toBe($before + 1)
        ->and(DB::table('team_user')
            ->where('user_id', $this->user->id)
            ->where('team_id', $this->team->id)
            ->value('github_app_id'))->toBe($this->githubApp->id)
        ->and($this->project->odooProfile?->github_app_id)->toBe($this->githubApp->id)
        ->and(session('from.switch_account'))->toBeTrue();

    $source = file_get_contents(app_path('Livewire/Project/Service/Configuration.php'));
    expect($source)
        ->toContain('function changeOdooGithubAccount')
        ->toContain('function connectAnotherGithubAccount')
        ->toContain('forceNew: true');
    expect(file_get_contents(resource_path('views/livewire/project/service/configuration.blade.php')))
        ->toContain('wire:click="changeOdooGithubAccount"');
});

it('clones the production branch onto a different branch and asks github for one token', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-clone-key',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);

    Http::fake(function ($request) {
        $url = $request->url();
        $method = strtoupper($request->method());
        $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/git/ref/heads/production')) {
            return Http::response(['object' => ['sha' => 'prodsha']], 200, $date);
        }
        if (str_contains($url, '/git/ref/heads/')) {
            return Http::response(['message' => 'Not Found'], 404, $date);
        }
        if ($method === 'POST' && str_contains($url, '/git/refs')) {
            return Http::response(['ref' => 'refs/heads/staging-3'], 201, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    OdooGit::cloneBranch($this->githubApp, 'acme/mi-empresa', 'production', 'staging-3');

    $posted = Http::recorded(
        fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/git/refs')
    )->values();
    $tokens = Http::recorded(
        fn ($request) => str_contains($request->url(), '/access_tokens')
    );
    expect($posted)->toHaveCount(1)
        ->and($posted[0][0]->data()['ref'])->toBe('refs/heads/staging-3')
        ->and($posted[0][0]->data()['sha'])->toBe('prodsha')
        ->and($tokens->count())->toBeLessThan(2);
});

it('rejects a staging branch that is already used', function () {
    expect(fn () => OdooGit::prepareStagingBranch($this->githubApp, 'acme/odoo', 'production', 'main', ['main']))
        ->toThrow(InvalidArgumentException::class, 'That branch is already used by this repository.');
});

it('refuses to create a staging branch that already exists on github', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-create-branch-key',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);

    Http::fake(function ($request) {
        $url = $request->url();
        $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/git/ref/heads/staging-1')) {
            return Http::response(['object' => ['sha' => 'already']], 200, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    expect(fn () => OdooGit::createStagingBranch($this->githubApp, 'acme/odoo', 'main', 'staging-1', ['main']))
        ->toThrow(InvalidArgumentException::class, 'That branch already exists on GitHub');
});

it('creates a new staging branch from production', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-create-from-prod-key',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);

    Http::fake(function ($request) {
        $url = $request->url();
        $method = strtoupper($request->method());
        $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/git/ref/heads/staging-2')) {
            return Http::response(['message' => 'Not Found'], 404, $date);
        }
        if (str_contains($url, '/git/ref/heads/main')) {
            return Http::response(['object' => ['sha' => 'prodsha']], 200, $date);
        }
        if ($method === 'POST' && str_contains($url, '/git/refs')) {
            return Http::response(['ref' => 'refs/heads/staging-2'], 201, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    OdooGit::createStagingBranch($this->githubApp, 'acme/odoo', 'main', 'staging-2', ['main']);

    $posted = Http::recorded(
        fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/git/refs')
    )->values();
    expect($posted)->toHaveCount(1)
        ->and($posted[0][0]->data()['ref'])->toBe('refs/heads/staging-2')
        ->and($posted[0][0]->data()['sha'])->toBe('prodsha');
});

it('starts a new staging branch from the repository default when production is missing', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-stage-key',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);

    Http::fake(function ($request) {
        $url = $request->url();
        $method = strtoupper($request->method());
        $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/git/ref/heads/main')) {
            return Http::response(['object' => ['sha' => 'defaultsha']], 200, $date);
        }
        if (str_contains($url, '/git/ref/heads/')) {
            return Http::response(['message' => 'Not Found'], 404, $date);
        }
        if ($method === 'GET' && str_contains($url, '/repos/acme/odoo')) {
            return Http::response(['default_branch' => 'main'], 200, $date);
        }
        if ($method === 'POST' && str_contains($url, '/git/refs')) {
            return Http::response(['ref' => 'refs/heads/staging-1'], 201, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    OdooGit::prepareStagingBranch($this->githubApp, 'acme/odoo', 'production', 'staging-1', ['main']);

    $posted = Http::recorded(
        fn ($request) => $request->method() === 'POST' && str_contains($request->url(), '/git/refs')
    )->values();
    expect($posted)->toHaveCount(1)
        ->and($posted[0][0]->data()['ref'])->toBe('refs/heads/staging-1')
        ->and($posted[0][0]->data()['sha'])->toBe('defaultsha');
});

it('loads one page of repositories and shows the github error', function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-repos-key',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);

    $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
    Http::fake(function ($request) use ($date) {
        $url = $request->url();
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/installation/repositories')) {
            return Http::response(['message' => 'Bad credentials'], 401, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    expect(fn () => OdooGit::repositories($this->githubApp))->toThrow(RuntimeException::class, 'Bad credentials');

    Http::fake(function ($request) use ($date) {
        $url = $request->url();
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/installation/repositories')) {
            return Http::response([
                'total_count' => 1,
                'repositories' => [[
                    'id' => 7,
                    'name' => 'odoo',
                    'default_branch' => 'main',
                    'owner' => ['login' => 'acme'],
                ]],
            ], 200, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    $repositories = OdooGit::repositories($this->githubApp);
    $pages = Http::recorded(
        fn ($request) => str_contains($request->url(), '/installation/repositories')
    );

    expect($repositories)->toHaveCount(1)
        ->and($repositories[0]['full_name'])->toBe('acme/odoo')
        ->and($pages)->toHaveCount(1);
});

it('creates the project repository without registering another github app', function () {
    actAsOdooGitPlatformOwner();
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-existing-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);
    OdooGit::rememberForUser($this->user->id, $this->team->id, $this->githubApp);
    Cache::flush();

    $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
    Http::fake(function ($request) use ($date) {
        $url = $request->url();
        $method = strtoupper($request->method());
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/app/installations/')) {
            return Http::response([
                'account' => ['login' => 'acme', 'type' => 'Organization'],
            ], 200, $date);
        }
        if ($method === 'POST' && str_contains($url, '/orgs/acme/repos')) {
            return Http::response([
                'id' => 44,
                'full_name' => 'acme/cliente-dos',
                'default_branch' => 'main',
            ], 201, $date);
        }
        if (str_contains($url, '/git/ref/heads/main')) {
            return Http::response(['object' => ['sha' => 'abc123']], 200, $date);
        }
        if ($method === 'POST' && str_contains($url, '/git/refs')) {
            return Http::response(['ref' => 'refs/heads/production'], 201, $date);
        }
        if (str_contains($url, '/git/ref/heads/')) {
            return Http::response(['message' => 'Not Found'], 404, $date);
        }
        if (str_contains($url, '/repos/acme/')) {
            return Http::response([
                'id' => 44,
                'full_name' => 'acme/cliente-dos',
                'default_branch' => 'main',
            ], 200, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    $before = GithubApp::query()->count();
    Livewire::test(AddEmpty::class)
        ->set('name', 'Cliente Dos')
        ->set('description', 'demo')
        ->set('service', 'odoo')
        ->set('odooVersion', '20')
        ->set('connectGithub', true)
        ->call('submit')
        ->assertRedirect();

    $project = Project::query()->where('name', 'Cliente Dos')->first();
    expect(GithubApp::query()->count())->toBe($before)
        ->and($project->odooProfile->git_repository)->toBeNull()
        ->and($project->odooProfile->github_app_id)->toBeNull();
});

it('keeps the project and waits to choose a repository when github is already connected', function () {
    actAsOdooGitPlatformOwner();
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    $privateKey = PrivateKey::create([
        'name' => 'odoo-existing-app',
        'private_key' => $pem,
        'is_git_related' => true,
        'team_id' => $this->team->id,
    ]);
    $this->githubApp->update([
        'private_key_id' => $privateKey->id,
        'webhook_secret' => 'odoo-hook',
    ]);
    OdooGit::rememberForUser($this->user->id, $this->team->id, $this->githubApp);
    Cache::flush();

    $date = ['Date' => gmdate('D, d M Y H:i:s').' GMT'];
    Http::fake(function ($request) use ($date) {
        $url = $request->url();
        if (str_contains($url, '/zen')) {
            return Http::response('Keep it logically awesome.', 200, $date);
        }
        if (str_contains($url, '/access_tokens')) {
            return Http::response(['token' => 'ghs_test'], 201, $date);
        }
        if (str_contains($url, '/app/installations/')) {
            return Http::response([
                'account' => ['login' => 'acme', 'type' => 'Organization'],
            ], 200, $date);
        }
        if (strtoupper($request->method()) === 'POST' && str_contains($url, '/orgs/acme/repos')) {
            return Http::response(['message' => 'Rate Limit Exceeded'], 403, $date);
        }

        return Http::response(['message' => 'unexpected '.$url], 500, $date);
    });

    $before = Project::query()->count();
    Livewire::test(AddEmpty::class)
        ->set('name', 'No Debe Quedar')
        ->set('description', 'demo')
        ->set('service', 'odoo')
        ->set('odooVersion', '20')
        ->set('connectGithub', true)
        ->call('submit')
        ->assertRedirect();

    $project = Project::query()->where('name', 'No Debe Quedar')->first();
    expect($project)->not->toBeNull()
        ->and($project->odooProfile->git_repository)->toBeNull()
        ->and(Project::query()->count())->toBe($before + 1);
});

it('names the database after the project and the branch', function () {
    $this->project->update(['name' => 'Mi Empresa']);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);

    expect(OdooGit::databaseName($service))->toBe('mi_empresa_production');

    $staging = $this->project->environments()->where('name', '!=', 'production')->first();
    $copied = Service::factory()->create([
        'environment_id' => $staging->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $copied->environment_variables()->createMany([
        ['key' => 'ODOO_DATABASE', 'value' => 'mi_empresa_production', 'is_preview' => false],
        ['key' => 'ODOO_LOGIN_TOKEN', 'value' => 'productiontokenproductiontokenproduction', 'is_preview' => false],
    ]);

    OdooGit::assignCopiedBranch($copied->fresh());

    expect($copied->environment_variables()->where('key', 'ODOO_DATABASE')->value('value'))->toBe(OdooGit::databaseName($copied->fresh()))
        ->and($copied->environment_variables()->where('key', 'ODOO_DATABASE')->value('value'))->not->toBe('mi_empresa_production')
        ->and($copied->environment_variables()->where('key', 'ODOO_LOGIN_TOKEN')->value('value'))->not->toBe('productiontokenproductiontokenproduction');

    OdooEnvironmentBranch::query()->create([
        'environment_id' => $production->id,
        'git_branch' => 'main',
    ]);

    expect(OdooGit::databaseName($service->fresh()))->toBe('mi_empresa_production')
        ->and($production->fresh()->odooBranch->git_branch)->toBe('main');
});

it('refuses a repository already used by another project', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    OdooGit::attachExisting($this->project, $this->githubApp, 'acme/odoo', 99, ['main'], $production, 'main');

    $other = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'Otro']);
    $other->enableOdoo('20');
    $otherProduction = $other->environments()->where('name', 'production')->first();

    expect(fn () => OdooGit::attachExisting($other, $this->githubApp, 'acme/odoo', 99, ['main'], $otherProduction, 'main'))
        ->toThrow(InvalidArgumentException::class, 'That repository is already used by another project.');
});

it('turns an existing odoo link into https', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $application = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'image' => 'odoo:20',
        'fqdn' => 'http://odoo.example.test:8069',
    ]);

    expect(OdooGit::useHttps($service))->toBeTrue()
        ->and($application->fresh()->fqdn)->toBe('https://odoo.example.test')
        ->and($application->fresh()->is_force_https_enabled)->toBeTrue()
        ->and(OdooGit::classifyCertificateIssuer('TRAEFIK DEFAULT CERT', 'TRAEFIK DEFAULT CERT', ''))->toBe('pending')
        ->and(OdooGit::classifyCertificateIssuer('R10', 'odoo.example.test', "Let's Encrypt"))->toBe('applied');

    $this->project->update(['name' => 'Mi Empresa']);
    OdooGit::prepareInstance($service);

    OdooGit::ensureLoginSecret($service);
    config(['cache.default' => 'array', 'app.maintenance.driver' => 'file']);

    expect(OdooGit::enterUrl($service->fresh()))->toStartWith('https://odoo.example.test/_odoo/paas/connect?expires=')
        ->and(OdooGit::databaseList($service->fresh()))->toBe([
            ['name' => 'mi_empresa_production', 'disabled' => false],
        ]);

    $this->get(route('project.service.odoo.enter', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
        'service_uuid' => $service->uuid,
    ]))->assertRedirectContains('https://odoo.example.test/_odoo/paas/connect?expires=');
});

it('turns a non-odoo catalog service fqdn into https so Traefik can terminate TLS', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'service_type' => 'demo-worker',
        'docker_compose_raw' => "services:\n  worker:\n    image: alpine\n    ports:\n      - 8080\n",
    ]);
    $application = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'worker',
        'image' => 'alpine',
        'fqdn' => 'http://worker.127.0.0.1.sslip.io',
    ]);

    expect(OdooGit::useHttps($service))->toBeTrue()
        ->and($application->fresh()->fqdn)->toBe('https://worker.127.0.0.1.sslip.io')
        ->and($application->fresh()->is_force_https_enabled)->toBeTrue();
});

it('upgrades scheme-less Coolify hosts to https for non-odoo Traefik ACME labels', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'service_type' => 'demo-worker',
        'docker_compose_raw' => "services:\n  worker:\n    image: alpine\n",
    ]);
    $application = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'worker',
        'image' => 'alpine',
        'fqdn' => 'worker.127.0.0.1.sslip.io',
        'is_force_https_enabled' => false,
    ]);

    expect(OdooGit::useHttps($service))->toBeTrue()
        ->and($application->fresh()->fqdn)->toBe('https://worker.127.0.0.1.sslip.io')
        ->and($application->fresh()->is_force_https_enabled)->toBeTrue();
});

it('keeps non-odoo services off the project odoo subdomain so Traefik Host rules do not collide', function () {
    instanceSettings()->update(['odoo_base_domain' => 'getodoo.sh']);
    $this->project->odooProfile->update(['subdomain' => 'acme']);

    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '203.0.113.55',
    ]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'service_type' => 'demo-worker',
        'uuid' => 'abcd1234ef',
        'docker_compose_raw' => "services:\n  worker:\n    image: alpine\n",
    ]);
    $application = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'worker',
        'image' => 'alpine',
        'fqdn' => 'http://worker.203.0.113.55.sslip.io',
    ]);

    expect(OdooGit::hostFor($this->project->fresh(), $production))->toBe('acme.getodoo.sh')
        ->and(OdooGit::useHttps($service->fresh(['applications', 'server', 'environment.project.odooProfile'])))->toBeTrue()
        ->and($application->fresh()->fqdn)->toBe('https://worker.203.0.113.55.sslip.io')
        ->and($application->fresh()->fqdn)->not->toContain('acme.getodoo.sh')
        ->and($application->fresh()->is_force_https_enabled)->toBeTrue();
});

it('assigns a coolify https url when a non-odoo app has no fqdn yet', function () {
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '198.51.100.20',
    ]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'service_type' => 'demo-worker',
        'uuid' => 'svcpublic01',
        'docker_compose_raw' => "services:\n  worker:\n    image: alpine\n",
    ]);
    $application = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'worker',
        'image' => 'alpine',
        'fqdn' => null,
    ]);

    expect(OdooGit::useHttps($service->fresh(['applications', 'server'])))->toBeTrue()
        ->and($application->fresh()->fqdn)->toStartWith('https://')
        ->and($application->fresh()->fqdn)->toContain('demo-worker-svcpublic01')
        ->and($application->fresh()->is_force_https_enabled)->toBeTrue();
});

it('keeps https on the primary catalog app and clears coolify-generated sidecar fqdns', function () {
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '159.69.56.112',
    ]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'service_type' => 'authentik',
        'uuid' => 'f78wytbvbxylmlqen49utpld',
        'docker_compose_raw' => "services:\n  authentik-server:\n    image: ghcr.io/goauthentik/server\n  authentik-worker:\n    image: ghcr.io/goauthentik/server\n",
    ]);
    $worker = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'authentik-worker',
        'image' => 'ghcr.io/goauthentik/server',
        'fqdn' => 'https://authentik-f78wytbvbxylmlqen49utpld.159.69.56.112.sslip.io',
        'is_force_https_enabled' => true,
    ]);
    $serverApp = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'authentik-server',
        'image' => 'ghcr.io/goauthentik/server',
        'fqdn' => 'http://authentikserver-f78wytbvbxylmlqen49utpld.159.69.56.112.sslip.io',
        'is_force_https_enabled' => false,
    ]);

    expect(OdooGit::useHttps($service->fresh(['applications', 'server'])))->toBeTrue()
        ->and($serverApp->fresh()->fqdn)->toBe('https://authentikserver-f78wytbvbxylmlqen49utpld.159.69.56.112.sslip.io')
        ->and($serverApp->fresh()->is_force_https_enabled)->toBeTrue()
        ->and($worker->fresh()->fqdn)->toBeNull()
        ->and($service->fresh(['applications'])->publicHttpsUrl())->toBe('https://authentikserver-f78wytbvbxylmlqen49utpld.159.69.56.112.sslip.io');
});

it('shows only the primary public url in service links not instance host ports', function () {
    instanceSettings()->update(['fqdn' => 'https://getcloud.sh']);

    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '159.69.56.112',
    ]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'service_type' => 'authentik',
        'uuid' => 'riiakz1kw8zxdt4t600phtcn',
        'docker_compose_raw' => "services:\n  authentik-server:\n    image: ghcr.io/goauthentik/server\n  authentik-worker:\n    image: ghcr.io/goauthentik/server\n",
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'authentik-worker',
        'image' => 'ghcr.io/goauthentik/server',
        'fqdn' => null,
        'ports' => '9000',
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'authentik-server',
        'image' => 'ghcr.io/goauthentik/server',
        'fqdn' => 'https://authentikserver-riiakz1kw8zxdt4t600phtcn.159.69.56.112.sslip.io',
        'ports' => '9000',
        'is_force_https_enabled' => true,
    ]);

    $links = (new Links($service->fresh(['applications'])))->links;

    expect($links)->toHaveCount(1)
        ->and($links->first())->toBe('https://authentikserver-riiakz1kw8zxdt4t600phtcn.159.69.56.112.sslip.io')
        ->and($links->all())->not->toContain('https://getcloud.sh:9000');
});

it('keeps the container listen port when upgrading a catalog https fqdn', function () {
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '159.69.56.112',
    ]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'service_type' => 'authentik',
        'uuid' => 'authentikport9000',
        'docker_compose_raw' => "services:\n  authentik-server:\n    image: ghcr.io/goauthentik/server\n",
    ]);
    $serverApp = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'authentik-server',
        'image' => 'ghcr.io/goauthentik/server',
        'fqdn' => 'http://authentikserver-authentikport9000.159.69.56.112.sslip.io:9000',
        'ports' => null,
        'is_force_https_enabled' => false,
    ]);

    expect(OdooGit::useHttps($service->fresh(['applications', 'server'])))->toBeTrue()
        ->and($serverApp->fresh()->fqdn)->toBe('https://authentikserver-authentikport9000.159.69.56.112.sslip.io')
        ->and($serverApp->fresh()->ports)->toBe('9000')
        ->and($serverApp->fresh()->is_force_https_enabled)->toBeTrue();
});

it('assigns the coolify https url to the primary app when a sidecar is empty', function () {
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '198.51.100.44',
    ]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'service_type' => 'authentik',
        'uuid' => 'primaryapp001',
        'docker_compose_raw' => "services:\n  authentik-server:\n    image: ghcr.io/goauthentik/server\n  authentik-worker:\n    image: ghcr.io/goauthentik/server\n",
    ]);
    $worker = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'authentik-worker',
        'image' => 'ghcr.io/goauthentik/server',
        'fqdn' => null,
    ]);
    $serverApp = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'authentik-server',
        'image' => 'ghcr.io/goauthentik/server',
        'fqdn' => null,
    ]);

    expect(OdooGit::useHttps($service->fresh(['applications', 'server'])))->toBeTrue()
        ->and($serverApp->fresh()->fqdn)->toContain('authentik-primaryapp001')
        ->and($serverApp->fresh()->is_force_https_enabled)->toBeTrue()
        ->and($worker->fresh()->fqdn)->toBeNull();
});

it('restarts odoo when the project subdomain changes so the proxy gets the address', function () {
    Bus::fake();
    instanceSettings()->update(['odoo_base_domain' => 'getodoo.sh']);
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '203.0.113.10',
    ]);
    $server->settings()->update(['is_reachable' => true, 'is_usable' => true]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $application = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://old.example.test',
    ]);
    OdooEnvironmentBranch::query()->updateOrCreate(
        ['environment_id' => $production->id],
        ['git_branch' => 'production', 'status' => 'idle', 'domain' => 'https://old.example.test'],
    );

    Livewire::test(Domains::class, ['service' => $service->fresh(['applications', 'server', 'environment.project.odooProfile', 'environment.odooBranch'])])
        ->set('odooSubdomain', 'sitio1')
        ->set('odooWorkers', 2)
        ->call('saveOdooRuntime')
        ->assertHasNoErrors()
        ->assertDispatched('success');

    $coolify = OdooGit::coolifyPublicUrl($service->fresh());
    expect($application->fresh()->fqdn)->toBe('https://sitio1.getodoo.sh')
        ->and($production->odooBranch()->first()->domain)->toBe('https://sitio1.getodoo.sh')
        ->and($production->odooBranch()->first()->subdomain)->toBe('sitio1')
        ->and($this->project->odooProfile->fresh()->workers)->toBe(2);

    assertStartServiceDispatched(1);

    Livewire::test(Domains::class, ['service' => $service->fresh(['applications', 'server', 'environment.project.odooProfile', 'environment.odooBranch'])])
        ->set('odooSubdomain', '')
        ->call('saveOdooRuntime')
        ->assertHasNoErrors();

    expect($this->project->odooProfile->fresh()->subdomain)->toBeNull()
        ->and($production->odooBranch()->first()->subdomain)->toBeNull()
        ->and($application->fresh()->fqdn)->toBe($coolify)
        ->and($application->fresh()->fqdn)->not->toContain('getodoo.sh')
        ->and($production->odooBranch()->first()->domain)->toBe($coolify);

    assertStartServiceDispatched(2);
});

it('keeps another environment host when this environment subdomain changes', function () {
    Bus::fake();
    instanceSettings()->update(['odoo_base_domain' => 'getodoo.sh']);
    $this->project->odooProfile->update(['subdomain' => 'v20prod', 'workers' => 0]);
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '203.0.113.10',
    ]);
    $server->settings()->update(['is_reachable' => true, 'is_usable' => true]);

    $production = $this->project->environments()->where('name', 'production')->first();
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    expect($staging)->not->toBeNull();

    $productionService = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $productionApp = ServiceApplication::create([
        'service_id' => $productionService->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://v20prod.getodoo.sh',
        'is_force_https_enabled' => true,
    ]);
    OdooEnvironmentBranch::query()->updateOrCreate(
        ['environment_id' => $production->id],
        [
            'git_branch' => 'main',
            'status' => 'idle',
            'domain' => 'https://v20prod.getodoo.sh',
            'subdomain' => 'v20prod',
        ],
    );

    $stagingService = Service::factory()->create([
        'environment_id' => $staging->id,
        'server_id' => $server->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:19\n",
    ]);
    $stagingApp = ServiceApplication::create([
        'service_id' => $stagingService->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:19',
        'fqdn' => 'https://old-staging.getodoo.sh',
        'is_force_https_enabled' => true,
    ]);
    OdooEnvironmentBranch::query()->updateOrCreate(
        ['environment_id' => $staging->id],
        [
            'git_branch' => 'staging',
            'status' => 'idle',
            'domain' => 'https://old-staging.getodoo.sh',
            'subdomain' => 'old-staging',
        ],
    );

    Livewire::test(Domains::class, ['service' => $stagingService->fresh(['applications', 'server', 'environment.project.odooProfile', 'environment.odooBranch'])])
        ->set('odooSubdomain', 'v19stage')
        ->set('odooWorkers', 1)
        ->call('saveOdooRuntime')
        ->assertHasNoErrors()
        ->assertDispatched('success');

    $expectedStaging = 'https://v19stage-staging-1-'.$staging->id.'.getodoo.sh';

    expect($stagingApp->fresh()->fqdn)->toBe($expectedStaging)
        ->and($staging->odooBranch()->first()->subdomain)->toBe('v19stage')
        ->and($staging->odooBranch()->first()->domain)->toBe($expectedStaging)
        ->and($productionApp->fresh()->fqdn)->toBe('https://v20prod.getodoo.sh')
        ->and($production->odooBranch()->first()->domain)->toBe('https://v20prod.getodoo.sh')
        ->and($production->odooBranch()->first()->subdomain)->toBe('v20prod')
        ->and($this->project->odooProfile->fresh()->subdomain)->toBe('v20prod')
        ->and(OdooGit::hostFor($this->project->fresh(), $production->fresh()))->toBe('v20prod.getodoo.sh')
        ->and(OdooGit::hostFor($this->project->fresh(), $staging->fresh()))
        ->toBe('v19stage-staging-1-'.$staging->id.'.getodoo.sh');

    assertStartServiceDispatched(1);
});

it('does not restart odoo when only workers change', function () {
    Bus::fake();
    instanceSettings()->update(['odoo_base_domain' => 'getodoo.sh']);
    $this->project->odooProfile->update(['subdomain' => 'sitio1', 'workers' => 0]);
    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'ip' => '203.0.113.10',
    ]);
    $server->settings()->update(['is_reachable' => true, 'is_usable' => true]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://sitio1.getodoo.sh',
        'is_force_https_enabled' => true,
    ]);
    OdooEnvironmentBranch::query()->updateOrCreate(
        ['environment_id' => $production->id],
        ['git_branch' => 'production', 'status' => 'idle', 'domain' => 'https://sitio1.getodoo.sh', 'workers' => 0],
    );

    Livewire::test(Domains::class, ['service' => $service->fresh(['applications', 'server', 'environment.project.odooProfile', 'environment.odooBranch'])])
        ->set('odooSubdomain', 'sitio1')
        ->set('odooWorkers', 4)
        ->call('saveOdooRuntime')
        ->assertHasNoErrors();

    expect($this->project->odooProfile->fresh()->workers)->toBe(4);
    assertStartServiceNotDispatched();
});

it('builds the odoo mail env from the instance smtp and not from the project', function () {
    instanceSettings()->update([
        'smtp_enabled' => true,
        'smtp_host' => 'smtp.example.com',
        'smtp_port' => 587,
        'smtp_encryption' => 'tls',
        'smtp_username' => 'mailer',
        'smtp_password' => 'se$cret',
        'smtp_from_address' => 'notifications@example.com',
    ]);

    $lines = OdooGit::mailEnvironmentLines();

    expect($lines)->toContain('GPSH_SMTP_HOST="smtp.example.com"')
        ->and($lines)->toContain('GPSH_SMTP_PORT="587"')
        ->and($lines)->toContain('GPSH_SMTP_ENCRYPTION="ssl"')
        ->and($lines)->toContain('GPSH_SMTP_PASSWORD="se$$cret"')
        ->and($lines)->toContain('GPSH_SMTP_FROM="notifications@example.com"')
        ->and($this->project->odooProfile->getAttributes())->not->toHaveKey('smtp_host');

    instanceSettings()->update(['smtp_enabled' => false]);

    $off = OdooGit::mailEnvironmentLines();

    expect($off)->toContain('GPSH_MAIL_LIMIT="20"')
        ->and($off)->not->toContain('GPSH_SMTP_HOST');
});

it('gives production and staging their own hosts and connects as a chosen user', function () {
    config(['cache.default' => 'array', 'app.maintenance.driver' => 'file']);
    instanceSettings()->update(['odoo_base_domain' => 'dev.odoo.com']);
    $this->project->odooProfile->update(['subdomain' => 'arielmim97-20demo', 'workers' => 2]);
    $production = $this->project->environments()->where('name', 'production')->first();
    $staging = $this->project->environments()->where('name', 'staging-1')->first();

    expect(OdooGit::hostFor($this->project->fresh(), $production))->toBe('arielmim97-20demo.dev.odoo.com')
        ->and(OdooGit::hostFor($this->project->fresh(), $staging))
        ->toBe('arielmim97-20demo-staging-1-'.$staging->id.'.dev.odoo.com');

    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $application = ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'image' => 'odoo:20',
        'fqdn' => 'http://odoo-random.sslip.io:8069',
    ]);
    $this->project->update(['name' => 'Mi Empresa']);
    OdooGit::prepareInstance($service);

    expect(OdooGit::useHttps($service))->toBeTrue()
        ->and($application->fresh()->fqdn)->toBe('https://arielmim97-20demo.dev.odoo.com')
        ->and(OdooGit::workerCount($service->fresh()))->toBe(2)
        ->and(OdooGit::enterUrl($service->fresh(), 'demo'))->toContain('&login=demo');

    Http::fake([
        'https://arielmim97-20demo.dev.odoo.com/_odoo/paas/users*' => Http::response([
            ['name' => 'Marc Demo', 'login' => 'demo'],
            ['name' => 'Broken', 'login' => 'not a login'],
        ]),
    ]);

    expect(OdooGit::internalUserName('{"en_US": "Marc Demo"}', 'demo'))->toBe('Marc Demo')
        ->and(OdooGit::parseInternalUserRows("demo\x1f{\"en_US\": \"Marc Demo\"}\nnot a login\x1fBroken\n"))->toBe([
            ['name' => 'Marc Demo', 'login' => 'demo'],
        ])
        ->and(OdooGit::internalUsers($service->fresh()))->toBe([
            ['name' => 'Marc Demo', 'login' => 'demo'],
        ]);

    $this->get(route('project.service.odoo.enter', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
        'service_uuid' => $service->uuid,
    ]).'?login=demo')->assertRedirectContains('login=demo');
});

it('copies the production database and files into staging and neutralizes only that copy', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    $compose = "services:\n  odoo:\n    image: odoo:20\n";
    $source = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => $compose,
    ]);
    $target = Service::factory()->create([
        'environment_id' => $staging->id,
        'docker_compose_raw' => $compose,
    ]);
    $sourcePassword = "s3cret\$quote'";
    $targetPassword = 'staging-secret';
    $source->environment_variables()->createMany([
        ['key' => 'ODOO_DATABASE', 'value' => 'acme_production', 'is_preview' => false],
        ['key' => 'SERVICE_USER_POSTGRES', 'value' => 'odoo', 'is_preview' => false],
        ['key' => 'SERVICE_PASSWORD_POSTGRES', 'value' => $sourcePassword, 'is_preview' => false],
    ]);
    $target->environment_variables()->createMany([
        ['key' => 'ODOO_DATABASE', 'value' => 'acme_staging_1', 'is_preview' => false],
        ['key' => 'SERVICE_USER_POSTGRES', 'value' => 'odoo', 'is_preview' => false],
        ['key' => 'SERVICE_PASSWORD_POSTGRES', 'value' => $targetPassword, 'is_preview' => false],
    ]);
    ServiceApplication::create([
        'service_id' => $target->id,
        'name' => 'odoo',
        'human_name' => 'Odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://staging.example.test',
    ]);

    $command = OdooGit::copyProductionDataCommand($source, $target);

    expect($command)->toContain('pg_dump')
        ->toContain('pick '.$source->id.' '.$source->uuid.' postgres')
        ->toContain('pick '.$target->id.' '.$target->uuid.' postgres')
        ->toContain('label=com.docker.compose.project=${project}')
        ->toContain('label=coolify.serviceId=${service_id}')
        ->toContain('docker ps -aq')
        ->toContain('*postgres*')
        ->toContain('acme_production')
        ->toContain('--no-owner')
        ->toContain(':/source:ro')
        ->toContain('id -u')
        ->toContain('chmod -R u+rwX /target')
        ->not->toContain('101:101')
        ->toContain('/var/lib/odoo')
        ->toContain('filestore/acme_production')
        ->toContain('filestore/acme_staging_1')
        ->toContain('dropdb')
        ->toContain('acme_staging_1')
        ->toContain('DROP TABLE IF EXISTS orm_signaling_registry, orm_signaling_assets')
        ->toContain('*stdlib*')
        ->toContain('--memory=512m')
        ->toContain('Not enough free disk to clone without filling the server.')
        ->toContain('docker stop "$dst_odoo"')
        ->not->toContain('docker stop "$src_odoo"')
        ->toContain('https://staging.example.test')
        ->toContain(base64_encode($sourcePassword))
        ->not->toContain($sourcePassword)
        ->not->toContain('postgresql-'.$source->uuid)
        ->not->toContain('postgresql-'.$target->uuid)
        ->not->toContain('service=postgresql')
        ->and(file_get_contents(app_path('Jobs/CloneOdooStagingJob.php')))->toContain('waitForServiceStart')
        ->and(file_get_contents(app_path('Jobs/CloneOdooStagingJob.php')))->toContain('OdooGit::copyProductionData')
        ->and(file_get_contents(app_path('Jobs/CloneOdooStagingJob.php')))->toContain('OdooGit::waitUntilOpen')
        ->and(file_get_contents(app_path('Jobs/CloneOdooStagingJob.php')))->toContain('isConfigurationChanged(true)')
        ->and(file_get_contents(app_path('Actions/Service/StartService.php')))->toContain('containersReadyCommand');

    $target->environment_variables()->where('key', 'ODOO_DATABASE')->first()->update(['value' => 'acme_production']);
    expect(fn () => OdooGit::copyProductionDataCommand($source->fresh(), $target->fresh()))
        ->toThrow(RuntimeException::class, 'The database copy refused to write production.');

    $source->environment()->associate($this->project->environments()->create(['name' => 'staging-copy-source', 'role' => 'staging']));
    $source->save();
    $target->environment_variables()->where('key', 'ODOO_DATABASE')->first()->update(['value' => 'acme_staging_1']);
    expect(OdooGit::copyProductionDataCommand($source->fresh(), $target->fresh()))->toContain('pg_dump');

    $target->environment()->associate($production);
    $target->save();
    expect(fn () => OdooGit::copyProductionDataCommand($source->fresh(), $target->fresh()))
        ->toThrow(RuntimeException::class, 'Only a staging database is neutralized.');
});

it('shows a launch or a clone on the environment row', function () {
    $environment = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $environment->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    Cache::put('launch-odoo-'.$service->uuid, [
        'step' => 2,
        'done' => false,
        'error' => null,
        'redirect' => null,
    ], now()->addMinutes(30));

    $html = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])->html();

    expect($html)->toContain('Starting the containers')
        ->and($html)->not->toContain('Creating the staging');

    Cache::forget('launch-odoo-'.$service->uuid);
    Cache::put('odoo-clone-'.$this->project->id.'-'.$this->user->id, [
        'step' => 2,
        'done' => false,
        'error' => 'The staging service did not start.',
        'redirect' => null,
        'environment' => null,
    ], now()->addMinutes(30));

    $failed = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])->html();

    expect($failed)->toContain('The staging service did not start.')
        ->and($failed)->toContain('pending-clone');
});

it('shows open odoo when the odoo container is up and the rest of the stack is not', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n  jupyter:\n    image: jupyter:1\n",
    ]);
    ServiceApplication::query()->create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://odoo.example.test',
        'status' => 'running:healthy',
    ]);
    ServiceApplication::query()->create([
        'service_id' => $service->id,
        'name' => 'jupyter',
        'image' => 'jupyter:1',
        'status' => 'exited',
    ]);

    expect(OdooGit::odooIsUp($service->fresh()))->toBeTrue()
        ->and($service->fresh()->isRunning())->toBeFalse();

    $href = route('project.service.odoo.enter', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
        'service_uuid' => $service->uuid,
    ]);

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->call('selectEnvironment', $production->uuid)
        ->assertSeeHtml($href);

    $service->applications()->where('name', 'odoo')->update(['status' => 'exited']);

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->call('selectEnvironment', $production->uuid)
        ->assertDontSeeHtml($href);
});

it('shows open odoo for the environment a notice points at', function () {
    $staging = $this->project->environments()->where('name', 'staging-1')->first();
    $service = Service::factory()->create([
        'environment_id' => $staging->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    ServiceApplication::query()->create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://staging.example.test',
        'status' => 'exited',
    ]);

    $href = route('project.service.odoo.enter', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $staging->uuid,
        'service_uuid' => $service->uuid,
    ]);

    Livewire::withQueryParams(['environment' => $staging->uuid])
        ->test(Show::class, ['project_uuid' => $this->project->uuid])
        ->assertDontSeeHtml($href);

    GpshNotice::query()->create([
        'title' => 'Odoo is up',
        'body' => 'The containers are running.',
        'audience' => 'clients',
        'kind' => 'mounted',
        'team_id' => $this->team->id,
        'service_id' => $service->id,
    ]);

    Livewire::withQueryParams(['environment' => $staging->uuid])
        ->test(Show::class, ['project_uuid' => $this->project->uuid])
        ->assertSeeHtml($href);
});

it('sends an empty odoo link back to the project', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);

    $this->get(route('project.service.odoo.enter', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
        'service_uuid' => $service->uuid,
    ]))->assertRedirect(route('project.show', [
        'project_uuid' => $this->project->uuid,
        'environment' => $production->uuid,
    ]));
});

it('reads whether a service is starting without loading the command log', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    $activity = Activity::create([
        'log_name' => 'default',
        'description' => str_repeat('x', 5000),
        'properties' => [
            'type_uuid' => $service->uuid,
            'status' => ProcessStatus::IN_PROGRESS->value,
        ],
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    expect($service->isStarting())->toBeTrue();
    $statusSql = collect(DB::getQueryLog())->pluck('query')->first(
        fn ($query): bool => str_contains((string) $query, 'activity_log')
    );
    DB::disableQueryLog();

    expect($statusSql)->toBeString()
        ->and($statusSql)->toContain('properties')
        ->and($statusSql)->not->toContain('description')
        ->and($statusSql)->not->toContain('*')
        ->and(RunRemoteProcess::readStatus($activity))->toBe(ProcessStatus::IN_PROGRESS->value)
        ->and(RunRemoteProcess::logContains($activity, 'The service containers are running.'))->toBeFalse();

    $activity->description = json_encode([['order' => 1, 'output' => 'The service containers are running.']], JSON_THROW_ON_ERROR);
    $activity->save();

    expect(RunRemoteProcess::logContains($activity->fresh(), 'The service containers are running.'))->toBeTrue();
});

it('deletes a loading environment and warns that production takes staging with it', function () {
    Queue::fake();
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    Cache::put('launch-odoo-'.$service->uuid, ['step' => 2, 'done' => false], 60);
    Cache::put('odoo-clone-project-'.$this->project->id, ['step' => 4, 'done' => false], 60);
    $activity = Activity::create([
        'log_name' => 'default',
        'description' => 'log',
        'properties' => [
            'type_uuid' => $service->uuid,
            'status' => ProcessStatus::IN_PROGRESS->value,
        ],
    ]);

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->call('selectEnvironment', $production->uuid)
        ->assertSee('Delete');

    Livewire::test(DeleteEnvironment::class, ['environment_id' => $production->id])
        ->assertSee('Deleting production also deletes these staging environments: staging-1, staging-2.')
        ->assertSee('Permanently delete all volumes associated with this resource.')
        ->call('delete', null, ['delete_volumes']);

    expect($this->project->environments()->pluck('name')->all())->toBe([])
        ->and(Cache::get('launch-odoo-'.$service->uuid))->toBeNull()
        ->and(Cache::get('odoo-clone-project-'.$this->project->id))->toBeNull()
        ->and(data_get($activity->fresh(), 'properties.status'))->toBe(ProcessStatus::CANCELLED->value);
    Queue::assertNotPushed(DeleteResourceJob::class, fn (DeleteResourceJob $job): bool => $job->deleteVolumes === false);
    expect(Cache::get('gpsh-volume-owners')[$service->uuid.'_odoo-extra-addons'] ?? null)->toMatchArray([
        'client' => $this->team->name,
        'environment' => 'production',
    ]);

    $this->withoutExceptionHandling();
    expect(fn () => $this->get(route('gpsh.owner-jupyter')))
        ->toThrow(fn (HttpException $exception): bool => $exception->getStatusCode() === 403);
});

it('creates production when an odoo project has no environments', function () {
    $this->project->environments->each->delete();

    $component = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->assertSee('Launch without GitHub')
        ->assertSee('Connect GitHub')
        ->call('continueOdoo');

    $production = $this->project->environments()->where('name', 'production')->first();
    expect($production)->not->toBeNull();
    $component->assertRedirect(route('project.resource.index', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
        'github' => '0',
    ]));
});

it('opens the repository choice when github is already installed on a recovered project', function () {
    $key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $this->githubApp->forceFill(['private_key_id' => $key->id])->save();
    $this->project->environments->each->delete();

    $component = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->assertSee('Launch without GitHub')
        ->call('continueOdoo');

    $production = $this->project->environments()->where('name', 'production')->first();
    $component->assertRedirect(route('project.resource.index', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
        'github' => '0',
    ]));

    Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->call('continueOdoo', true)
        ->assertRedirect(route('project.resource.index', [
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $production->uuid,
            'launch' => 'choose',
        ]));
});

it('asks for a repository before launching when github is ready', function () {
    $source = file_get_contents(app_path('Livewire/Project/Concerns/LaunchesCatalogService.php'));

    expect($source)
        ->toContain('skipGithubChoice')
        ->toContain("request()->query('github') === '0'")
        ->toContain("'launch' => 'choose'")
        ->toContain('LaunchOdooProjectJob::dispatch');

    // Job only runs for explicit Launch without GitHub; plain Launch opens configuration.
    expect(preg_match(
        '/if \(\$skipGithubChoice\) \{.*?LaunchOdooProjectJob::dispatch/s',
        $source
    ))->toBe(1);
});

it('tells the owner when the owner jupyter or its certificate was missing', function () {
    expect(OdooJupyter::ownerRepairMessage('gpsh-owner-status before=present running=true cert=applied', 'jupyter.example.test'))->toBeNull()
        ->and(OdooJupyter::ownerRepairMessage('gpsh-owner-status before=missing running=true cert=pending', 'jupyter.example.test'))
        ->toContain('was not running')
        ->toContain('jupyter.example.test')
        ->and(OdooJupyter::ownerRepairMessage('gpsh-owner-status before=present running=false cert=applied', 'jupyter.example.test'))
        ->toContain('did not start');
});

it('lists odoo admin credentials on environment keys and updates the stored password', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    OdooGit::prepareInstance($service);

    $cards = EnvironmentKeysCatalog::forEnvironment($production->fresh(['services']));
    expect($cards)->toHaveCount(1)
        ->and($cards[0]['kind'])->toBe('odoo')
        ->and(collect($cards[0]['credentials'])->firstWhere('key', 'ODOO_ADMIN_PASSWORD')['value'])
        ->not->toBe('');

    $original = OdooGit::runtimeValue($service->fresh(), 'ODOO_ADMIN_PASSWORD');

    $component = Livewire::test(EnvironmentKeys::class, [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $production->uuid,
    ]);
    if (! $component->get('unlocked')) {
        $component->set('unlockPassword', 'password')
            ->call('unlockKeys')
            ->assertSet('unlocked', true);
    }
    $component
        ->set('odooAdminPassword', 'NewAdminPass99')
        ->set('odooAdminPasswordConfirmation', 'NewAdminPass99')
        ->call('saveOdooAdminPassword')
        ->assertHasNoErrors()
        ->assertDispatched('success');

    expect(OdooGit::runtimeValue($service->fresh(), 'ODOO_ADMIN_PASSWORD'))->toBe('NewAdminPass99')
        ->and(OdooGit::runtimeValue($service->fresh(), 'ODOO_ADMIN_PASSWORD'))->not->toBe($original);

    $component->call('applyStoredOdooAdminPassword')
        ->assertHasNoErrors()
        ->assertDispatched('success');

    if (! shouldSkipPasswordConfirmation()) {
        Livewire::test(EnvironmentKeys::class, [
            'project_uuid' => $this->project->uuid,
            'environment_uuid' => $production->uuid,
        ])
            ->call('lockKeys')
            ->set('unlockPassword', 'wrong-password')
            ->call('unlockKeys')
            ->assertSet('unlocked', false)
            ->assertDispatched('error');
    }
});

it('assigns the odoo admin password over the paas http endpoint', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    OdooGit::prepareInstance($service);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://odoo-keys.example.test',
        'exclude_from_status' => false,
    ]);
    OdooGit::ensureLoginSecret($service);
    $key = OdooGit::loginKey($service->fresh());

    Http::fake([
        'odoo-keys.example.test/_odoo/paas/set_admin_password' => Http::response('gpsh-password-set', 200),
    ]);

    expect(OdooGit::applyAdminPasswordViaHttp($service->fresh(), 'AssignedPass99'))->toBeTrue();

    Http::assertSent(function ($request) use ($key) {
        return str_contains($request->url(), '/_odoo/paas/set_admin_password')
            && ! isset($request['token'])
            && $request['signature'] === hash_hmac('sha256', implode('|', ['password', hash('sha256', 'AssignedPass99'), $request['expires'], $request['nonce']]), $key)
            && $request['password'] === 'AssignedPass99';
    });
});

it('refuses apply admin password over http when odoo denies the token', function () {
    $production = $this->project->environments()->where('name', 'production')->first();
    $service = Service::factory()->create([
        'environment_id' => $production->id,
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);
    OdooGit::prepareInstance($service);
    ServiceApplication::create([
        'service_id' => $service->id,
        'name' => 'odoo',
        'image' => 'odoo:20',
        'fqdn' => 'https://odoo-keys-deny.example.test',
        'exclude_from_status' => false,
    ]);

    Http::fake([
        'odoo-keys-deny.example.test/_odoo/paas/set_admin_password' => Http::response('denied', 403),
    ]);

    expect(OdooGit::applyAdminPasswordViaHttp($service->fresh(), 'AssignedPass99'))->toBeFalse();
});

function odooAddonsPushFixture(): array
{
    $key = PrivateKey::factory()->create(['team_id' => test()->team->id]);
    $server = Server::factory()->create(['team_id' => test()->team->id, 'private_key_id' => $key->id]);
    $destination = $server->standaloneDockers()->first() ?? StandaloneDocker::factory()->create(['server_id' => $server->id]);
    $production = test()->project->environments()->where('name', 'production')->firstOrFail();
    Service::create([
        'name' => 'odoo-production',
        'environment_id' => $production->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'service_type' => 'odoo',
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n  postgresql:\n    image: postgres:16-alpine\n",
        'docker_compose' => "services:\n  odoo:\n    image: odoo:20\n  postgresql:\n    image: postgres:16-alpine\n",
        'jupyter_enabled' => true,
    ]);
    OdooGit::attachExisting(test()->project, test()->githubApp, 'Arielmim97/odoogp20', 1427635072, ['main'], $production, 'main');
    test()->githubApp->update(['webhook_secret' => 'odoo-hook']);

    return [$production, Application::query()->where('is_odoo_addons', true)->firstOrFail()];
}

function sendOdooPush(string $sha): TestResponse
{
    $payload = json_encode([
        'ref' => 'refs/heads/main',
        'repository' => ['id' => 1427635072],
        'after' => $sha,
        'head_commit' => ['id' => $sha, 'message' => 'Update invoices', 'author' => ['username' => 'ana']],
        'commits' => [['message' => 'Update invoices']],
    ]);

    return test()->call('POST', '/webhooks/source/github/events', [], [], [], [
        'HTTP_X-GitHub-Event' => 'push',
        'HTTP_X-GitHub-Hook-Installation-Target-Id' => (string) test()->githubApp->app_id,
        'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $payload, 'odoo-hook'),
        'CONTENT_TYPE' => 'application/json',
    ], $payload);
}

it('syncs and restarts odoo once per push, recording the deployment on the addons row', function () {
    [, $application] = odooAddonsPushFixture();
    $sha = str_repeat('a1b2c3d4', 5);
    Queue::fake();

    sendOdooPush($sha)->assertOk();

    Queue::assertPushed(SyncOdooAddonsJob::class, 1);
    Queue::assertPushed(SyncOdooAddonsJob::class, fn (SyncOdooAddonsJob $job): bool => $job->application_deployment_queue_id > 0
        && $job->odooEnvironmentBranchId > 0
        && ($job->commit['sha'] ?? null) === $sha);
    $deployments = $application->deployment_queue()->get();
    expect($deployments)->toHaveCount(1)
        ->and($deployments->first()->commit)->toBe($sha)
        ->and($deployments->first()->commit_message)->toBe('Update invoices')
        ->and($deployments->first()->status)->toBe('in_progress');

    // GitHub redelivers the same push while it is still running: nothing new starts.
    sendOdooPush($sha)->assertOk();
    Queue::assertPushed(SyncOdooAddonsJob::class, 1);
    expect($application->deployment_queue()->count())->toBe(1);
});

it('gives each owner of the same team their own github account', function () {
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'odoo-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $secondOwner = User::factory()->create();
    $secondOwner->teams()->attach($this->team, ['role' => 'owner']);
    // The second owner's app has the lowest id, which the old fallback picked for everyone.
    $this->githubApp->update(['private_key_id' => $keyId, 'user_id' => $secondOwner->id]);
    $mine = GithubApp::create([
        'name' => 'Mine',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 321,
        'installation_id' => 654,
        'private_key_id' => $keyId,
        'team_id' => $this->team->id,
        'user_id' => $this->user->id,
        'is_public' => false,
    ]);

    expect(OdooGit::userApp($this->team->id, $this->user->id)?->is($mine))->toBeTrue()
        ->and(OdooGit::installedApp($this->team->id, $secondOwner->id)?->is($this->githubApp))->toBeTrue();
});

it('never hands a member another member github account and starts their own instead', function () {
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'odoo-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $secondOwner = User::factory()->create();
    $secondOwner->teams()->attach($this->team, ['role' => 'owner']);
    $this->githubApp->update(['private_key_id' => $keyId, 'user_id' => $secondOwner->id]);
    $legacyClaimed = GithubApp::create([
        'name' => 'Legacy',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 777,
        'installation_id' => 888,
        'private_key_id' => $keyId,
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);
    OdooGit::rememberForUser($secondOwner->id, $this->team->id, $legacyClaimed);
    $othersDraft = GithubApp::create([
        'name' => 'gpsh1',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'team_id' => $this->team->id,
        'user_id' => $secondOwner->id,
    ]);

    expect(OdooGit::userApp($this->team->id, $this->user->id))->toBeNull();

    $app = OdooGit::beginConnect($this->project);

    expect($app->is($this->githubApp))->toBeFalse()
        ->and($app->is($legacyClaimed))->toBeFalse()
        ->and($app->is($othersDraft))->toBeFalse()
        ->and((int) $app->user_id)->toBe($this->user->id);
});

it('changes account by installing the shared github app on the member account', function () {
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'odoo-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $secondOwner = User::factory()->create();
    $secondOwner->teams()->attach($this->team, ['role' => 'owner']);
    $this->githubApp->update(['name' => 'acme-github', 'private_key_id' => $keyId, 'webhook_secret' => 'hook', 'client_id' => 'cid', 'user_id' => $secondOwner->id]);
    Http::fake(['https://api.github.com/apps/*' => Http::response(['slug' => 'acme-github'])]);
    $before = GithubApp::query()->count();
    OdooGit::rememberForUser($this->user->id, $this->team->id, $this->githubApp);

    $app = OdooGit::beginConnect($this->project, forceNew: true);

    expect((int) $app->app_id)->toBe((int) $this->githubApp->app_id)
        ->and($app->is($this->githubApp))->toBeFalse()
        ->and($app->installation_id)->toBeNull()
        ->and((int) $app->user_id)->toBe($this->user->id)
        ->and((int) $app->private_key_id)->toBe($keyId)
        ->and($app->webhook_secret)->toBe('hook')
        ->and(getInstallationPath($app))->toStartWith('https://github.com/apps/acme-github/installations/new')
        ->and(OdooGit::beginConnect($this->project, forceNew: true)->is($app))->toBeTrue()
        ->and(GithubApp::query()->count())->toBe($before + 1)
        ->and($this->githubApp->fresh()->installation_id)->toBe(456);
});

it('registers a new github app when the existing one is private to another account', function () {
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'odoo-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->githubApp->update(['private_key_id' => $keyId, 'webhook_secret' => 'hook']);
    Http::fake(['https://api.github.com/apps/*' => Http::response(['message' => 'Not Found'], 404)]);

    $app = OdooGit::beginConnect($this->project, forceNew: true);

    expect($app->app_id)->toBeNull()
        ->and((int) $app->user_id)->toBe($this->user->id);
});

it('routes a github webhook to the row of the installation that sent it', function () {
    $this->githubApp->update(['webhook_secret' => null]);
    GithubApp::create([
        'name' => 'Acme GitHub',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => $this->githubApp->app_id,
        'installation_id' => 999,
        'webhook_secret' => 'member-hook',
        'team_id' => $this->team->id,
        'is_public' => false,
    ]);

    $payload = json_encode([
        'ref' => 'refs/heads/main',
        'repository' => ['id' => 4242],
        'installation' => ['id' => 999],
        'commits' => [],
    ]);
    $response = $this->call('POST', '/webhooks/source/github/events', [], [], [], [
        'HTTP_X-GitHub-Event' => 'push',
        'HTTP_X-GitHub-Hook-Installation-Target-Id' => (string) $this->githubApp->app_id,
        'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $payload, 'member-hook'),
        'CONTENT_TYPE' => 'application/json',
    ], $payload);

    $response->assertOk();
    expect($response->getContent())->not->toContain('Invalid signature');
});

it('installs the one platform github app for a member of another team', function () {
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'platform-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->githubApp->update(['name' => 'acme-github', 'private_key_id' => $keyId, 'webhook_secret' => 'hook']);
    Http::fake(['https://api.github.com/apps/*' => Http::response(['slug' => 'acme-github'])]);
    $client = User::factory()->create();
    $clientTeam = Team::factory()->create();
    $client->teams()->attach($clientTeam, ['role' => 'owner']);
    $this->actingAs($client);
    session(['currentTeam' => $clientTeam]);
    $project = Project::factory()->create(['team_id' => $clientTeam->id]);
    $project->enableOdoo('20');

    $app = OdooGit::beginConnect($project);

    expect((int) $app->team_id)->toBe((int) $clientTeam->id)
        ->and((int) $app->app_id)->toBe((int) $this->githubApp->app_id)
        ->and((int) $app->user_id)->toBe($client->id)
        ->and($app->installation_id)->toBeNull()
        ->and(GithubApp::query()->where('app_id', $this->githubApp->app_id)->whereNull('installation_id')->count())->toBe(1);
});

it('lets a member pick one of their own github accounts for a project but not someone else', function () {
    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'odoo-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $secondOwner = User::factory()->create();
    $secondOwner->teams()->attach($this->team, ['role' => 'owner']);
    $this->githubApp->update(['private_key_id' => $keyId, 'user_id' => $secondOwner->id]);
    $mine = GithubApp::create([
        'name' => 'Mine',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 777,
        'private_key_id' => $keyId,
        'team_id' => $this->team->id,
        'user_id' => $this->user->id,
        'is_public' => false,
    ]);

    $production = $this->project->environments()->where('name', 'production')->firstOrFail();
    expect(OdooGit::memberApps($this->team->id, $this->user->id)->pluck('id')->all())->toBe([$mine->id])
        ->and(fn () => OdooGit::useAccountForEnvironment($production, $this->githubApp, $this->user->id))->toThrow(InvalidArgumentException::class);

    OdooGit::useAccountForEnvironment($production, $mine, $this->user->id);

    expect((int) $this->project->odooProfile->fresh()->github_app_id)->toBe($mine->id)
        ->and(OdooGit::userApp($this->team->id, $this->user->id)?->is($mine))->toBeTrue();
});
