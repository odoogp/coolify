<?php

use App\Jobs\AssociateOdooGithubRepositoryJob;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\HandleComponents\CorruptComponentPayloadException;

uses(RefreshDatabase::class);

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
    $this->environment = $this->project->environments()->where('name', 'production')->firstOrFail();
    $server = Server::factory()->create(['team_id' => $this->team->id]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->first()
        ?? StandaloneDocker::create(['name' => 'local', 'network' => 'coolify', 'server_id' => $server->id]);
    $this->service = Service::factory()->create([
        'environment_id' => $this->environment->id,
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:20\n",
    ]);

    $keyId = DB::table('private_keys')->insertGetId([
        'uuid' => (string) str()->uuid(),
        'name' => 'odoo-github',
        'private_key' => 'test-key',
        'is_git_related' => true,
        'team_id' => $this->team->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $this->githubApp = GithubApp::create([
        'name' => 'acme-github',
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'app_id' => 123,
        'installation_id' => 456,
        'private_key_id' => $keyId,
        'team_id' => $this->team->id,
        'user_id' => $this->user->id,
        'is_public' => false,
    ]);
    Cache::put('github-installation-account:'.$this->githubApp->id, ['login' => 'acme', 'type' => 'User'], now()->addHour());
});

/**
 * The browser sends the component snapshot back to /livewire/update. Livewire turns a
 * TypeError there into a bare 419 ("This page has expired") when debug is off.
 */
it('associates an existing repository through a real livewire request without expiring the page', function () {
    config(['app.debug' => true, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Queue::fake();
    Http::preventStrayRequests();

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
        'odooPanel' => 'github',
    ]));
    $page->assertOk();

    preg_match('/wire:snapshot="([^"]+)"[^>]*wire:effects="[^"]*"[^>]*wire:id="[^"]+"[^>]*wire:name="project\.service\.configuration"/', $page->getContent(), $match);
    if ($match === []) {
        preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
        $snapshots = collect($all[1])->map(fn ($raw) => html_entity_decode($raw));
        $snapshot = $snapshots->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));
    } else {
        $snapshot = html_entity_decode($match[1]);
    }
    expect($snapshot)->not->toBeNull();

    $response = $this->postJson('/livewire/update', [
        '_token' => csrf_token(),
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => [
                'odooRepoMode' => 'existing',
                'odooRepositoryId' => 1499383298,
                'odooRepositoryFullName' => 'Arielmim97/GEA',
                'odooBranch' => 'main',
                'odooGithubBranches' => ['main'],
            ],
            'calls' => [['path' => '', 'method' => 'associateOdooRepository', 'params' => []]],
        ]],
    ], ['X-Livewire' => 'true']);

    expect($response->status())->not->toBe(419);
    $response->assertOk();
    expect($response->json('components.0.effects.html') ?? '')->not->toContain('Connect a GitHub account');

    // The queue worker runs the job (no browser session there), then the page polls.
    $job = null;
    Queue::assertPushed(AssociateOdooGithubRepositoryJob::class, function ($pushed) use (&$job) {
        $job = $pushed;

        return true;
    });
    $job->handle();
    $this->actingAs($this->user);

    $poll = $this->postJson('/livewire/update', [
        '_token' => csrf_token(),
        'components' => [[
            'snapshot' => $response->json('components.0.snapshot'),
            'updates' => [],
            'calls' => [['path' => '', 'method' => 'refreshAssociateProgress', 'params' => []]],
        ]],
    ], ['X-Livewire' => 'true']);

    expect($poll->status())->not->toBe(419);
    $poll->assertOk();
});

function livewireCall(object $test, string $snapshot, string $method, array $params = [], array $updates = []): TestResponse
{
    return $test->postJson('/livewire/update', [
        '_token' => csrf_token(),
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => $updates,
            'calls' => $method === '' ? [] : [['path' => '', 'method' => $method, 'params' => $params]],
        ]],
    ], ['X-Livewire' => 'true']);
}

it('loads repositories, picks one and associates it like the browser does', function () {
    config(['app.debug' => true, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Queue::fake();
    Cache::put('github-installation-token:'.$this->githubApp->id, 'test-token', 3000);
    $repositories = collect(range(1, 211))->map(fn (int $i): array => [
        'id' => 1499383000 + $i,
        'name' => $i === 211 ? 'GEA' : 'repo-'.$i,
        'owner' => ['login' => 'Arielmim97'],
        'default_branch' => 'main',
    ])->all();
    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response(['total_count' => 211, 'repositories' => $repositories]),
        'https://api.github.com/repos/Arielmim97/GEA/branches*' => Http::response([['name' => 'main']]),
        '*' => Http::response([], 200),
    ]);

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
        'odooPanel' => 'github',
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));

    $steps = [
        ['reloadOdooRepositories', [], ['odooRepoMode' => 'existing']],
        ['', [], ['odooRepositoryId' => 1499383211]],
        ['associateOdooRepository', [], []],
    ];
    foreach ($steps as [$method, $params, $updates]) {
        $response = livewireCall($this, $snapshot, $method, $params, $updates);
        expect($response->status())->toBe(200, $method.' → '.$response->status().' '.substr((string) $response->getContent(), 0, 600));
        $snapshot = $response->json('components.0.snapshot');
    }

    Queue::assertPushed(AssociateOdooGithubRepositoryJob::class);
});

it('logs why livewire answered 419 instead of hiding it', function () {
    config(['app.debug' => false, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Log::spy();

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));

    livewireCall($this, $snapshot, '', [], ['odooRepositoryId' => 'not-a-number'])->assertStatus(419);

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
        return $message === 'Livewire update answered 419'
            && $context['component'] === 'project.service.configuration'
            && $context['updates'] === ['odooRepositoryId']
            && $context['exception'] === TypeError::class
            && str_contains($context['message'], 'odooRepositoryId');
    })->once();
});

it('logs a tampered livewire snapshot before answering 419', function () {
    config(['app.debug' => false, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Log::spy();

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));
    $tampered = json_decode($snapshot, true);
    $tampered['data']['odooBranch'] = 'changed';

    livewireCall($this, json_encode($tampered), '', [], [])->assertStatus(419);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $message === 'Livewire update answered 419'
        && $context['exception'] === CorruptComponentPayloadException::class)->once();
});

it('shows the validation message instead of expiring the page when associating without a branch', function () {
    config(['app.debug' => false, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Queue::fake();

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));

    $response = livewireCall($this, $snapshot, 'associateOdooRepository', [], [
        'odooRepoMode' => 'existing',
        'odooRepositoryId' => 1499383298,
        'odooRepositoryFullName' => 'Arielmim97/GEA',
        'odooBranch' => '',
    ]);

    $response->assertOk();
    expect(json_encode($response->json('components.0.effects.dispatches')))->toContain('Choose a GitHub branch');
    Queue::assertNothingPushed();
});

it('loads the branches of the repository the project already uses when the list loads', function () {
    config(['app.debug' => false, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Cache::put('github-installation-token:'.$this->githubApp->id, 'test-token', 3000);
    $this->project->odooProfile->update([
        'github_app_id' => $this->githubApp->id,
        'repository_id' => 1499383211,
        'git_repository' => 'Arielmim97/GEA',
    ]);
    $staging = $this->project->environments()->create(['name' => 'gea']);
    $this->service->update(['environment_id' => $staging->id]);
    $this->project->environments()->where('name', 'production')->firstOrFail()
        ->odooBranch()->updateOrCreate([], ['git_branch' => 'main', 'git_repository' => 'Arielmim97/GEA']);
    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response(['total_count' => 1, 'repositories' => [[
            'id' => 1499383211, 'name' => 'GEA', 'owner' => ['login' => 'Arielmim97'], 'default_branch' => 'main',
        ]]]),
        'https://api.github.com/repos/Arielmim97/GEA/branches*' => Http::response([['name' => 'main'], ['name' => 'gea']]),
        '*' => Http::response([], 200),
    ]);

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $staging->uuid,
        'service_uuid' => $this->service->uuid,
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));

    $response = livewireCall($this, $snapshot, 'reloadOdooRepositories')->assertOk();
    $data = json_decode($response->json('components.0.snapshot'), true)['data'];

    expect($data['odooRepositoryId'])->toBe(1499383211)
        ->and($data['odooRepositoryFullName'])->toBe('Arielmim97/GEA')
        ->and($data['odooGithubBranches'][0])->toBe(['main', 'gea'])
        ->and($data['odooBranch'])->toBe('gea');
    expect($response->json('components.0.effects.html'))->toContain('odooBranch');
});

it('says the picked repository has no branches instead of hiding the branch field', function () {
    config(['app.debug' => false, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Cache::put('github-installation-token:'.$this->githubApp->id, 'test-token', 3000);
    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response(['total_count' => 1, 'repositories' => [[
            'id' => 1499383211, 'name' => 'GEA', 'owner' => ['login' => 'Arielmim97'], 'default_branch' => 'main',
        ]]]),
        'https://api.github.com/repos/Arielmim97/GEA/branches*' => Http::response([]),
        '*' => Http::response([], 200),
    ]);

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));

    $snapshot = livewireCall($this, $snapshot, 'reloadOdooRepositories', [], ['odooRepoMode' => 'existing'])->assertOk()->json('components.0.snapshot');
    $html = livewireCall($this, $snapshot, '', [], ['odooRepositoryId' => 1499383211])->assertOk()->json('components.0.effects.html');

    expect($html)
        ->toContain('id="odooBranch-trigger"')
        ->toContain('Arielmim97/GEA has no branches yet');
});

it('starts an empty repository with a README and a branch for the environment', function () {
    config(['app.debug' => false, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Cache::put('github-installation-token:'.$this->githubApp->id, 'test-token', 3000);
    $gea = $this->project->environments()->create(['name' => 'gea']);
    $this->service->update(['environment_id' => $gea->id]);
    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response(['total_count' => 1, 'repositories' => [[
            'id' => 1499383211, 'name' => 'GEA', 'owner' => ['login' => 'Arielmim97'], 'default_branch' => 'main',
        ]]]),
        'https://api.github.com/repos/Arielmim97/GEA/branches*' => Http::sequence()
            ->push([])
            ->push([['name' => 'main'], ['name' => 'gea']]),
        'https://api.github.com/repos/Arielmim97/GEA/contents/README.md' => Http::response(['commit' => ['sha' => 'abc123']], 201),
        'https://api.github.com/repos/Arielmim97/GEA/git/refs' => Http::response(['ref' => 'refs/heads/gea'], 201),
        'https://api.github.com/repos/Arielmim97/GEA' => Http::response(['default_branch' => 'main']),
        '*' => Http::response([], 200),
    ]);

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $gea->uuid,
        'service_uuid' => $this->service->uuid,
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));

    $snapshot = livewireCall($this, $snapshot, 'reloadOdooRepositories', [], ['odooRepoMode' => 'existing'])->assertOk()->json('components.0.snapshot');
    $picked = livewireCall($this, $snapshot, '', [], ['odooRepositoryId' => 1499383211])->assertOk();
    expect($picked->json('components.0.effects.html'))->toContain('initializeOdooRepository');

    $response = livewireCall($this, $picked->json('components.0.snapshot'), 'initializeOdooRepository')->assertOk();
    $data = json_decode($response->json('components.0.snapshot'), true)['data'];

    expect($data['odooGithubBranches'][0])->toBe(['main', 'gea'])
        ->and($data['odooBranch'])->toBe('gea');
    Http::assertSent(fn ($request) => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/repos/Arielmim97/GEA/contents/README.md')
        && base64_decode($request['content']) === "# GEA\n");
    Http::assertSent(fn ($request) => $request->method() === 'POST'
        && str_ends_with($request->url(), '/repos/Arielmim97/GEA/git/refs')
        && $request['ref'] === 'refs/heads/gea'
        && $request['sha'] === 'abc123');
});

it('does not touch a repository that already has branches', function () {
    config(['app.debug' => false, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Cache::put('github-installation-token:'.$this->githubApp->id, 'test-token', 3000);
    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response(['total_count' => 1, 'repositories' => [[
            'id' => 1499383211, 'name' => 'GEA', 'owner' => ['login' => 'Arielmim97'], 'default_branch' => 'main',
        ]]]),
        'https://api.github.com/repos/Arielmim97/GEA/branches*' => Http::response([['name' => 'main']]),
        '*' => Http::response([], 200),
    ]);

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));

    $snapshot = livewireCall($this, $snapshot, 'reloadOdooRepositories', [], ['odooRepoMode' => 'existing'])->assertOk()->json('components.0.snapshot');
    $snapshot = livewireCall($this, $snapshot, '', [], ['odooRepositoryId' => 1499383211])->assertOk()->json('components.0.snapshot');
    livewireCall($this, $snapshot, 'initializeOdooRepository')->assertOk();

    Http::assertNotSent(fn ($request) => in_array($request->method(), ['PUT', 'POST'], true));
});

it('rebuilds the branch picker when refresh brings a new github branch', function () {
    config(['app.debug' => false, 'app.maintenance.driver' => 'file', 'cache.default' => 'array']);
    Cache::put('github-installation-token:'.$this->githubApp->id, 'test-token', 3000);
    Http::fake([
        'https://api.github.com/installation/repositories*' => Http::response(['total_count' => 1, 'repositories' => [[
            'id' => 1499383211, 'name' => 'contagp', 'owner' => ['login' => 'Arielmim97'], 'default_branch' => 'main',
        ]]]),
        'https://api.github.com/repos/Arielmim97/contagp/branches*' => Http::sequence()
            ->push([['name' => 'main']])
            ->whenEmpty(Http::response([['name' => 'main'], ['name' => 'produccion']])),
        '*' => Http::response([], 200),
    ]);

    $page = $this->get(route('project.service.configuration', [
        'project_uuid' => $this->project->uuid,
        'environment_uuid' => $this->environment->uuid,
        'service_uuid' => $this->service->uuid,
    ]))->assertOk();
    preg_match_all('/wire:snapshot="([^"]+)"/', $page->getContent(), $all);
    $snapshot = collect($all[1])->map(fn ($raw) => html_entity_decode($raw))
        ->first(fn ($raw) => str_contains($raw, 'project.service.configuration'));

    $snapshot = livewireCall($this, $snapshot, 'reloadOdooRepositories', [], ['odooRepoMode' => 'existing'])->assertOk()->json('components.0.snapshot');
    $first = livewireCall($this, $snapshot, '', [], ['odooRepositoryId' => 1499383211])->assertOk();
    $second = livewireCall($this, $first->json('components.0.snapshot'), 'reloadOdooRepositories')->assertOk();

    $keyOf = function (string $html): string {
        preg_match('/wire:key="(odoo-branch-picker-[^"]+)"/', $html, $match);

        return $match[1] ?? '';
    };
    $firstKey = $keyOf((string) $first->json('components.0.effects.html'));
    $secondHtml = (string) $second->json('components.0.effects.html');

    // Alpine keeps the options it was first given: a new key makes Livewire rebuild the picker.
    expect($firstKey)->not->toBe('')
        ->and($keyOf($secondHtml))->not->toBe('')
        ->and($keyOf($secondHtml))->not->toBe($firstKey)
        ->and($secondHtml)->toContain('produccion');
});
