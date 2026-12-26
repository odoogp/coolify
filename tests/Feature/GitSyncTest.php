<?php

use App\Jobs\SyncServiceGitJob;
use App\Livewire\Project\Service\GitSync;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\LocalPersistentVolume;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\ServiceGitSync;
use App\Models\Team;
use App\Models\User;
use App\Support\GitSync\GitCheckout;
use App\Support\GitSync\GitCommit;
use App\Support\GitSync\GithubCommitStatus;
use App\Support\GitSync\GitSyncAdapters;
use App\Support\GitSync\GitSyncRunner;
use App\Support\GitSync\N8nGitSync;
use App\Support\GitSync\WebsiteGitSync;
use App\Support\GitSync\WordPressGitSync;
use App\Support\OdooGit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/**
 * Records commands instead of running them over SSH.
 */
class FakeGitSyncRunner extends GitSyncRunner
{
    /** @var list<list<string>> */
    public array $calls = [];

    public ?string $failOn = null;

    public function run(array $commands, Server $server): string
    {
        $this->calls[] = $commands;
        $joined = implode("\n", $commands);
        if ($this->failOn !== null && str_contains($joined, $this->failOn)) {
            throw new RuntimeException('git clone failed: branch not found');
        }
        if (str_contains($joined, 'log -1')) {
            return str_repeat('a', 40)."\tAna\tAdd landing theme\n";
        }

        return '';
    }
}

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    Cache::flush();

    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->environment = $this->project->environments()->first();
    $key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $this->server = Server::factory()->create(['team_id' => $this->team->id, 'private_key_id' => $key->id]);

    $this->githubApp = GithubApp::create([
        'name' => 'GetCloud',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 456,
        'team_id' => $this->team->id,
        'is_public' => false,
        'private_key_id' => $key->id,
    ]);
    // Skip the JWT exchange: an installation token is already cached.
    Cache::put('github-installation-token:'.$this->githubApp->id, 'test-token', 3000);

    $this->makeService = function (string $type): Service {
        $service = Service::factory()->create([
            'environment_id' => $this->environment->id,
            'server_id' => $this->server->id,
            'service_type' => $type,
            'docker_compose_raw' => "services:\n  app:\n    image: nginx:alpine\n",
        ]);

        return $service;
    };
});

it('keeps the odoo addons checkout byte-for-byte while sharing it', function () {
    $odoo = OdooGit::cloneCommands('svc_odoo-extra-addons', 'https://example.test/acme/odoo.git', 'production');

    expect($odoo)->toBe(GitCheckout::commands('svc_odoo-extra-addons', 'https://example.test/acme/odoo.git', 'production'))
        ->and($odoo[1])->toContain("-v 'svc_odoo-extra-addons':/addons alpine/git")
        ->and($odoo[1])->toContain('! -name .gpsh -exec rm -rf {} +')
        ->and($odoo[1])->toContain('chown -R 100:101 /addons || true');

    $generic = implode("\n", GitCheckout::commands('svc_getcloud-git', 'https://example.test/acme/site.git', 'main', mount: '/repo', preserve: [], owner: null));
    expect($generic)->toContain(':/repo alpine/git')
        ->and($generic)->toContain('git -C /repo fetch --depth 1')
        ->and($generic)->not->toContain('gpsh-keep')
        ->and($generic)->not->toContain('chown');
});

it('reads the pushed commit and ignores branch deletions', function () {
    $commit = GitCommit::fromPushPayload([
        'after' => str_repeat('b', 40),
        'head_commit' => [
            'id' => str_repeat('c', 40),
            'message' => "Fix footer\n\nLonger body",
            'url' => 'https://github.com/acme/site/commit/'.str_repeat('c', 40),
            'author' => ['name' => 'Ana Pérez', 'username' => 'ana'],
        ],
    ]);

    expect($commit->sha)->toBe(str_repeat('c', 40))
        ->and($commit->message)->toBe('Fix footer')
        ->and($commit->author)->toBe('ana')
        ->and($commit->shortSha())->toBe('ccccccc')
        ->and(GitCommit::fromPushPayload(['after' => str_repeat('0', 40)]))->toBeNull();
});

it('gives each top service the github interaction that fits it', function (string $type, ?string $adapter, bool $hasReason) {
    $service = ($this->makeService)($type);

    expect(GitSyncAdapters::for($service)?->key())->toBe($adapter)
        ->and(GitSyncAdapters::reasonWithoutGit($service) !== null)->toBe($hasReason);
})->with([
    'odoo keeps its own flow' => ['odoo', null, false],
    'wordpress' => ['wordpress-with-mariadb', 'wordpress', false],
    'n8n' => ['n8n-with-postgresql', 'n8n', false],
    'website' => ['website', 'website', false],
    'evolution api' => ['evolution-api', null, true],
    'chatwoot' => ['chatwoot', null, true],
    'uptime kuma' => ['uptime-kuma-with-mariadb', null, true],
    'metabase' => ['metabase', null, true],
    'nextcloud' => ['nextcloud-with-postgres', null, true],
    'vaultwarden' => ['vaultwarden', null, true],
    'umami' => ['umami', null, true],
    'unrelated service' => ['ghost', null, false],
]);

it('copies only repository themes and plugins into the wordpress volume', function () {
    $service = ($this->makeService)('wordpress-with-mariadb');
    $application = ServiceApplication::create(['service_id' => $service->id, 'name' => 'wordpress', 'image' => 'wordpress:latest']);
    LocalPersistentVolume::create([
        'name' => $service->uuid.'_wordpress-files',
        'mount_path' => '/var/www/html',
        'resource_id' => $application->id,
        'resource_type' => $application->getMorphClass(),
    ]);

    $adapter = new WordPressGitSync;
    $command = implode("\n", $adapter->applyCommands($service->fresh(), 'checkout'));

    expect($command)->toContain("-v 'checkout':/repo:ro")
        ->and($command)->toContain("-v '".$service->uuid."_wordpress-files':/site")
        ->and($command)->toContain('themes plugins mu-plugins')
        ->and($command)->toContain('chown -R 33:33 /site/wp-content')
        ->and($command)->not->toContain('rm -rf /site/wp-content;')
        ->and($adapter->applicationsToRestart($service))->toBe([]);
});

it('publishes the repository as the website and keeps the old copy until the new one is ready', function () {
    $service = ($this->makeService)('website');
    $adapter = new WebsiteGitSync;
    $command = implode("\n", $adapter->applyCommands($service->fresh(), 'checkout'));

    expect($command)->toContain("-v 'checkout':/repo:ro")
        ->and($command)->toContain("-v '".$service->uuid."_website-files':/site")
        ->and(strpos($command, 'cp -R'))->toBeLessThan(strpos($command, 'mv /site/next /site/current'))
        ->and($command)->toContain('No index.html')
        ->and($adapter->applicationsToRestart($service))->toBe([]);
});

it('offers the website service in the catalog with the same compose as its template file', function () {
    $template = get_service_templates()->get('website');
    $compose = base64_decode((string) data_get($template, 'compose'));

    expect(data_get($template, 'port'))->toBe('80')
        ->and(public_path((string) data_get($template, 'logo')))->toBeFile()
        ->and(file_get_contents(base_path('templates/compose/website.yaml')))->toEndWith($compose);
});

it('imports n8n workflows into the running container and survives the non-root sudo parser', function () {
    $service = ($this->makeService)('n8n-with-postgresql');
    ServiceApplication::create(['service_id' => $service->id, 'name' => 'n8n', 'image' => 'n8nio/n8n']);
    ServiceApplication::create(['service_id' => $service->id, 'name' => 'n8n-worker', 'image' => 'n8nio/n8n']);
    $adapter = new N8nGitSync;
    $commands = $adapter->applyCommands($service->fresh(), 'checkout');

    expect($commands[0])->toContain("docker exec -i 'n8n-".$service->uuid."' sh -c")
        ->and($commands[1])->toContain('n8n import:workflow --separate --input=/tmp/getcloud-workflows')
        ->and($commands[1])->toContain('n8n update:workflow --id=')
        ->and($adapter->applicationsToRestart($service->fresh()))->toBe(['n8n']);

    $this->server->update(['user' => 'deploy']);
    $sudo = parseCommandsByLineForSudo(collect($commands), $this->server->fresh());
    expect($sudo[0])->toStartWith("sudo bash -c 'docker run")
        ->and($sudo[0])->not->toContain('| sudo docker exec');
});

it('queues a sync only for services following the pushed repository and branch', function () {
    Bus::fake([SyncServiceGitJob::class]);
    $site = ($this->makeService)('wordpress-with-mariadb');
    $other = ($this->makeService)('wordpress-with-mariadb');
    $following = ServiceGitSync::create(['service_id' => $site->id, 'github_app_id' => $this->githubApp->id, 'repository' => 'acme/site', 'repository_id' => 77, 'git_branch' => 'main']);
    ServiceGitSync::create(['service_id' => $other->id, 'github_app_id' => $this->githubApp->id, 'repository' => 'acme/site', 'repository_id' => 77, 'git_branch' => 'develop']);

    $count = ServiceGitSync::queueForPush($this->githubApp, 77, 'main', new GitCommit(str_repeat('d', 40), 'Ship'));

    expect($count)->toBe(1)
        ->and($following->fresh()->status)->toBe(ServiceGitSync::STATUS_UPDATING);
    Bus::assertDispatched(SyncServiceGitJob::class, fn (SyncServiceGitJob $job): bool => $job->serviceGitSyncId === $following->id
        && $job->commit['sha'] === str_repeat('d', 40));
    Bus::assertDispatchedTimes(SyncServiceGitJob::class, 1);
});

it('syncs, records the commit and reports pending then success to github', function () {
    Http::fake(['api.github.com/*' => Http::response(['state' => 'success'], 201)]);
    $runner = new FakeGitSyncRunner;
    app()->instance(GitSyncRunner::class, $runner);
    $service = ($this->makeService)('wordpress-with-mariadb');
    $sync = ServiceGitSync::create(['service_id' => $service->id, 'github_app_id' => $this->githubApp->id, 'repository' => 'acme/site', 'repository_id' => 77, 'git_branch' => 'main']);

    app()->call([new SyncServiceGitJob($sync->id, ['sha' => str_repeat('a', 40)]), 'handle']);

    $sync->refresh();
    expect($sync->status)->toBe(ServiceGitSync::STATUS_IDLE)
        ->and($sync->last_commit_sha)->toBe(str_repeat('a', 40))
        ->and($sync->last_commit_message)->toBe('Add landing theme')
        ->and($sync->last_commit_author)->toBe('Ana')
        ->and($sync->last_synced_at)->not->toBeNull()
        ->and(implode("\n", $runner->calls[0]))->toContain("clone --depth 1 --branch '\\''main'\\''")
        ->and(implode("\n", $runner->calls[0]))->toContain($service->uuid.'_getcloud-git')
        ->and(implode("\n", end($runner->calls)))->toContain('/site/wp-content');

    $states = collect(Http::recorded())->map(fn (array $pair): string => $pair[0]['state']);
    expect($states->all())->toBe([GithubCommitStatus::PENDING, GithubCommitStatus::SUCCESS]);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/repos/acme/site/statuses/'.str_repeat('a', 40))
        && $request['context'] === GithubCommitStatus::CONTEXT);
});

it('marks the sync failed, keeps the reason and reports failure to github', function () {
    Http::fake(['api.github.com/*' => Http::response([], 201)]);
    $runner = new FakeGitSyncRunner;
    $runner->failOn = 'clone --depth';
    app()->instance(GitSyncRunner::class, $runner);
    $service = ($this->makeService)('n8n-with-postgresql');
    $sync = ServiceGitSync::create(['service_id' => $service->id, 'github_app_id' => $this->githubApp->id, 'repository' => 'acme/flows', 'repository_id' => 78, 'git_branch' => 'main']);

    app()->call([new SyncServiceGitJob($sync->id, ['sha' => str_repeat('e', 40)]), 'handle']);

    $sync->refresh();
    expect($sync->status)->toBe(ServiceGitSync::STATUS_FAILED)
        ->and($sync->last_error)->toContain('branch not found');
    expect(collect(Http::recorded())->map(fn (array $pair): string => $pair[0]['state'])->last())->toBe(GithubCommitStatus::FAILURE);
});

it('never lets a github status error break the deploy', function () {
    Http::fake(['api.github.com/*' => Http::response(['message' => 'Resource not accessible by integration'], 403)]);

    expect(GithubCommitStatus::report($this->githubApp, 'acme/site', new GitCommit(str_repeat('f', 40)), GithubCommitStatus::SUCCESS, 'ok'))->toBeFalse()
        ->and(GithubCommitStatus::report($this->githubApp, 'not a repo', new GitCommit(str_repeat('f', 40)), GithubCommitStatus::SUCCESS, 'ok'))->toBeFalse()
        ->and(GithubCommitStatus::report(null, 'acme/site', new GitCommit(str_repeat('f', 40)), GithubCommitStatus::SUCCESS, 'ok'))->toBeFalse();
});

it('explains why a secrets service does not link github', function () {
    $service = ($this->makeService)('vaultwarden');

    Livewire::test(GitSync::class, ['service' => $service])
        ->assertSee(__('This service does not use GitHub.'))
        ->assertSee(__('Vaultwarden holds passwords. Secrets must never be stored in a Git repository.'))
        ->assertDontSee(__('Link and sync'));
});

it('links a repository the installation lists and starts the first sync', function () {
    Bus::fake([SyncServiceGitJob::class]);
    Http::fake([
        'api.github.com/installation/repositories*' => Http::response([
            'total_count' => 1,
            'repositories' => [['id' => 77, 'full_name' => 'acme/site', 'name' => 'site', 'owner' => ['login' => 'acme'], 'default_branch' => 'main']],
        ]),
        'api.github.com/repos/acme/site/branches*' => Http::response([['name' => 'main'], ['name' => 'develop']]),
    ]);
    $service = ($this->makeService)('wordpress-with-mariadb');

    Livewire::test(GitSync::class, ['service' => $service])
        ->call('loadRepositories')
        ->assertSet('repositories', ['acme/site' => 77])
        ->set('repository', 'acme/site')
        ->assertSet('branch', 'main')
        ->call('save');

    $sync = ServiceGitSync::query()->where('service_id', $service->id)->first();
    expect($sync)->not->toBeNull()
        ->and($sync->repository)->toBe('acme/site')
        ->and($sync->repository_id)->toBe(77)
        ->and($sync->git_branch)->toBe('main');
    Bus::assertDispatched(SyncServiceGitJob::class);
});

it('refuses a repository the installation did not list', function () {
    Bus::fake([SyncServiceGitJob::class]);
    $service = ($this->makeService)('wordpress-with-mariadb');

    Livewire::test(GitSync::class, ['service' => $service])
        ->set('repository', 'someone-else/private')
        ->call('save');

    expect(ServiceGitSync::query()->count())->toBe(0);
    Bus::assertNotDispatched(SyncServiceGitJob::class);
});

it('never writes the github token into a checkout that odoo, jupyter or clients can read', function () {
    $url = 'https://x-access-token:ghs_secret%2Fvalue@github.com/acme/odoo.git';
    $header = 'AUTHORIZATION: basic '.base64_encode('x-access-token:ghs_secret/value');
    $scripts = [
        'checkout' => implode("\n", GitCheckout::commands('svc_odoo-extra-addons', $url, 'main')),
        'first push' => implode("\n", OdooGit::pushCommands('svc_odoo-extra-addons', $url, 'main')),
        'owner modules' => implode("\n", OdooGit::ownerRepositoryCommands($url, 'main', 'acme/odoo')),
        'owner package' => implode("\n", OdooGit::installOwnerPackageCommands('svc_odoo-extra-addons', $url, 'main', 'acme/odoo')),
    ];

    foreach ($scripts as $name => $script) {
        expect($script)->not->toContain('ghs_secret')
            ->and($script)->not->toContain('x-access-token:')
            ->and($script)->toContain(base64_encode('x-access-token:ghs_secret/value'))
            ->and($script)->toContain('https://github.com/acme/odoo.git');
    }
    // A checkout an older build left with the token in origin gets the plain URL back.
    expect($scripts['checkout'])->toContain("remote set-url origin '\\''https://github.com/acme/odoo.git'\\''")
        ->and($scripts['owner modules'])->toContain("remote set-url origin '\\''https://github.com/acme/odoo.git'\\''")
        ->and(remove_iip("git -c 'http.extraHeader={$header}' fetch"))->not->toContain(base64_encode('x-access-token:ghs_secret/value'));
});

it('leaves a url without credentials untouched', function () {
    expect(GitCheckout::splitCredentials('https://example.test/acme/odoo.git'))->toBe(['https://example.test/acme/odoo.git', '']);
});
