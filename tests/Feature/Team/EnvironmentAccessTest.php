<?php

use App\Livewire\Dashboard;
use App\Livewire\GlobalSearch;
use App\Livewire\Team\InviteLink;
use App\Livewire\Team\Member;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\Environment;
use App\Models\GpshNotice;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\ScheduledTask;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceApplication;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\AdminCreationQuota;
use App\Support\EnvironmentAccess;
use App\Support\GpshNotices;
use App\Support\OdooRepositoryAccess;
use App\Support\TerminalGuard;
use App\Support\WorkspaceNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    seedOdooComposeVersions();
    InstanceSettings::query()->find(0) ?? InstanceSettings::query()->forceCreate(['id' => 0]);
    $root = Team::query()->find(0) ?? Team::factory()->create(['id' => 0]);
    $this->platformOwner = User::factory()->create();
    $this->platformOwner->teams()->attach($root, ['role' => 'owner']);

    $this->team = Team::factory()->create();
    $this->platformOwner->teams()->attach($this->team, ['role' => 'owner']);
    $this->clientOwner = User::factory()->create();
    $this->clientOwner->teams()->attach($this->team, ['role' => 'owner']);
    $this->member = User::factory()->create();
    $this->member->teams()->attach($this->team, ['role' => 'member']);

    $key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
    $server = Server::factory()->create(['team_id' => $this->team->id, 'private_key_id' => $key->id]);
    $docker = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();
    $this->project = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'OdooGP']);
    $this->otherProject = Project::factory()->create(['team_id' => $this->team->id, 'name' => 'Secreto']);
    $make = function (Project $project, string $name) use ($server, $docker): array {
        $environment = $project->environments()->create(['name' => $name]);
        $base = ['environment_id' => $environment->id, 'destination_id' => $docker->id, 'destination_type' => $docker->getMorphClass()];
        $service = Service::factory()->create([...$base, 'server_id' => $server->id, 'name' => 'servicio-'.$name,
            'docker_compose_raw' => "services:\n  odoo:\n    image: odoo:18\n"]);
        $container = ServiceApplication::query()->create(['service_id' => $service->id, 'name' => 'odoo']);
        $application = Application::factory()->create([...$base, 'name' => 'app-'.$name]);
        $deployment = ApplicationDeploymentQueue::query()->create(['application_id' => (string) $application->id,
            'deployment_uuid' => 'despliegue-'.$name, 'server_id' => $server->id, 'status' => 'queued']);
        $task = ScheduledTask::query()->create(['name' => 'tarea', 'command' => 'ls', 'frequency' => 'daily',
            'service_id' => $service->id, 'team_id' => $this->team->id]);

        return compact('environment', 'service', 'container', 'application', 'deployment', 'task');
    };
    $this->contagp = $make($this->project, 'contagp');
    $this->hr = $make($this->project, 'odoogp-hr');
    $this->secret = $make($this->otherProject, 'interno');
});

function limitTo(array $environmentIds): void
{
    test()->member->teams()->updateExistingPivot(test()->team->id, ['environment_ids' => json_encode($environmentIds)]);
}

function signIn(User $user): User
{
    $user = $user->fresh();
    test()->actingAs($user);
    session(['currentTeam' => test()->team]);

    return $user;
}

it('hides everything outside the chosen environment', function () {
    limitTo([$this->contagp['environment']->id]);
    signIn($this->member);

    expect(Environment::query()->pluck('id')->all())->toBe([$this->contagp['environment']->id])
        ->and(Project::ownedByCurrentTeam()->pluck('id')->all())->toBe([$this->project->id]);
    foreach (['service' => Service::class, 'container' => ServiceApplication::class, 'application' => Application::class,
        'deployment' => ApplicationDeploymentQueue::class, 'task' => ScheduledTask::class] as $key => $model) {
        expect($model::query()->pluck('id')->all())->toBe([$this->contagp[$key]->id], $model);
    }
});

it('keeps the whole team visible without a limit', function () {
    signIn($this->member);

    expect(Environment::ownedByCurrentTeam()->pluck('name'))->toContain('contagp', 'odoogp-hr', 'interno')
        ->and(Project::ownedByCurrentTeam()->count())->toBe(2)
        ->and(ApplicationDeploymentQueue::query()->count())->toBe(3);
});

it('shows nothing when the only allowed environment is gone', function () {
    limitTo([999999]);
    signIn($this->member);

    expect(Environment::query()->count())->toBe(0)->and(Project::query()->count())->toBe(0);
});

it('does not limit the person in their other teams', function () {
    $other = Team::factory()->create();
    $this->member->teams()->attach($other, ['role' => 'owner']);
    $own = Project::factory()->create(['team_id' => $other->id]);
    limitTo([$this->contagp['environment']->id]);
    signIn($this->member);

    expect(Project::query()->pluck('id')->all())->toEqualCanonicalizing([$this->project->id, $own->id]);
});

it('answers 404 on direct links to hidden environments and opens the allowed one', function () {
    limitTo([$this->contagp['environment']->id]);
    signIn($this->member);
    $link = fn (string $route, array $row, Project $project) => route($route, [
        'project_uuid' => $project->uuid,
        'environment_uuid' => $row['environment']->uuid,
        'service_uuid' => $row['service']->uuid,
    ]);

    $this->get(route('project.show', ['project_uuid' => $this->project->uuid]))
        ->assertSuccessful()->assertSee('contagp')->assertDontSee('odoogp-hr');
    $this->get($link('project.service.configuration', $this->contagp, $this->project))->assertSuccessful();
    foreach (['project.service.configuration', 'project.service.odoo.enter', 'project.service.logs'] as $route) {
        expect($this->get($link($route, $this->hr, $this->project))->status())->not->toBe(200);
    }
    $this->get($link('project.service.odoo.enter', $this->hr, $this->project))->assertNotFound();
});

it('closes the team sections and leaves home and projects', function () {
    limitTo([$this->contagp['environment']->id]);
    signIn($this->member);

    foreach (['server.index', 'team.member.index', 'storage.index', 'security.private-key.index', 'shared-variables.index', 'terminal', 'workspace.settings', 'source.all'] as $route) {
        $this->get(route($route))->assertForbidden();
    }
    $this->get(route('dashboard'))->assertSuccessful();
    $this->get(route('project.index'))->assertSuccessful()->assertDontSee('Secreto');
    expect(WorkspaceNavigation::sidebar()->pluck('key')->all())->toBe(['home', 'projects']);
    Livewire::test(Dashboard::class)->assertSet('servers', fn ($servers) => $servers->isEmpty())->assertDontSee('Secreto');
});

it('does not take search results from the team cache', function () {
    signIn($this->clientOwner);
    Livewire::test(GlobalSearch::class)->call('openSearchModal')
        ->assertSet('allSearchableItems', fn ($items) => collect($items)->contains('name', 'servicio-odoogp-hr'));

    limitTo([$this->contagp['environment']->id]);
    signIn($this->member);
    Livewire::test(GlobalSearch::class)->call('openSearchModal')
        ->assertSet('allSearchableItems', fn ($items) => collect($items)->contains('name', 'servicio-contagp')
            && ! collect($items)->contains('name', 'servicio-odoogp-hr')
            && ! collect($items)->contains('type', 'server'));
});

it('only opens the terminal of the allowed environment', function () {
    limitTo([$this->contagp['environment']->id]);
    $member = signIn($this->member);

    expect(TerminalGuard::canOpenContainer($member, 'odoo-'.$this->contagp['service']->uuid))->toBeTrue()
        ->and(TerminalGuard::canOpenContainer($member, 'odoo-'.$this->hr['service']->uuid))->toBeFalse();
});

it('does not announce notices of hidden services', function () {
    $kind = GpshNotices::kinds()[0];
    foreach (['contagp', 'hr'] as $row) {
        GpshNotice::query()->create(['title' => $row, 'body' => '-', 'audience' => 'clients', 'kind' => $kind,
            'team_id' => $this->team->id, 'service_id' => $this->{$row}['service']->id]);
    }
    limitTo([$this->contagp['environment']->id]);

    expect(GpshNotices::forUser(signIn($this->member))->pluck('title')->all())->toBe(['contagp']);
});

it('refuses the api and the shared repositories', function () {
    InstanceSettings::query()->whereKey(0)->update(['is_api_enabled' => true]);
    signIn($this->member);
    $token = $this->member->createToken('lectura', ['read'])->plainTextToken;
    $this->member->teams()->updateExistingPivot($this->team->id, ['odoo_abilities' => json_encode(['odoo.staging.deploy'])]);
    expect(app(OdooRepositoryAccess::class)->canPush($this->member->fresh(), $this->team->id))->toBeTrue();

    limitTo([$this->contagp['environment']->id]);

    expect(app(OdooRepositoryAccess::class)->canPush($this->member->fresh(), $this->team->id))->toBeFalse();
    auth()->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/projects')->assertForbidden();
});

it('lets the platform owner limit a member and undo it', function () {
    signIn($this->platformOwner);
    Livewire::test(Member::class, ['member' => $this->member])
        ->assertSee(__('Can only see the environments I choose'))
        ->set('limitEnvironments', true)
        ->set('environmentIds', [(string) $this->contagp['environment']->id])
        ->call('saveEnvironmentAccess')->assertHasNoErrors()->assertDispatched('success');
    expect(EnvironmentAccess::restrictions($this->member->fresh()))->toBe([$this->team->id => [$this->contagp['environment']->id]]);

    Livewire::test(Member::class, ['member' => $this->member->fresh()])
        ->assertSet('limitEnvironments', true)
        ->set('limitEnvironments', false)
        ->call('saveEnvironmentAccess')->assertDispatched('success');
    expect(EnvironmentAccess::restrictions($this->member->fresh()))->toBe([]);
});

it('keeps the member settings closed behind buttons that show what is saved', function () {
    signIn($this->platformOwner);
    $this->member->teams()->updateExistingPivot($this->team->id, ['odoo_abilities' => json_encode(['odoo.staging.deploy', 'odoo.backup.create'])]);
    $total = Environment::query()->whereRelation('project', 'team_id', $this->team->id)->count();

    $html = Livewire::test(Member::class, ['member' => $this->member->fresh()])
        ->assertSeeHtml('x-data="{ section: null }"')
        ->assertSeeHtml('wire:submit="saveOdooAbilities" x-show="section === \'odoo\'" x-cloak')
        ->assertSeeHtml('wire:submit="saveEnvironmentAccess" x-show="section === \'environments\'" x-cloak')
        ->assertSee(__(':count of :total on', ['count' => 2, 'total' => 5]))
        ->assertSee(__('Sees all'))
        ->html();
    expect(substr_count($html, 'data-member-section-toggle='))->toBe(2);

    $chosen = __('Sees :count of :total', ['count' => 1, 'total' => $total]);
    Livewire::test(Member::class, ['member' => $this->member->fresh()])
        ->set('limitEnvironments', true)
        ->set('environmentIds', [(string) $this->contagp['environment']->id])
        ->assertSee(__('Sees all'))->assertDontSee($chosen)
        ->call('saveEnvironmentAccess')
        ->assertSee($chosen)
        ->assertViewHas('memberRole', 'member')
        ->assertSeeHtml('wire:click="makeAdmin"');

    signIn($this->clientOwner);
    Livewire::test(Member::class, ['member' => $this->platformOwner])->assertDontSeeHtml('data-member-section-toggle=');
});

it('rejects an empty choice and environments of another team', function () {
    $foreign = Project::factory()->create(['team_id' => Team::factory()->create()->id])->environments()->create(['name' => 'ajeno']);
    signIn($this->platformOwner);

    foreach ([[], [$foreign->id]] as $choice) {
        Livewire::test(Member::class, ['member' => $this->member])
            ->set('limitEnvironments', true)->set('environmentIds', $choice)
            ->call('saveEnvironmentAccess')->assertHasErrors('environmentIds');
    }
    expect(EnvironmentAccess::restrictions($this->member->fresh()))->toBe([]);
});

it('is not available to the owner of a client team', function () {
    signIn($this->clientOwner);
    Livewire::test(Member::class, ['member' => $this->member])
        ->assertDontSee(__('Can only see the environments I choose'))
        ->set('limitEnvironments', true)->set('environmentIds', [$this->contagp['environment']->id])
        ->call('saveEnvironmentAccess')->assertDispatched('error');

    expect(EnvironmentAccess::restrictions($this->member->fresh()))->toBe([]);
});

it('does not promote a limited member', function (string $action) {
    limitTo([$this->contagp['environment']->id]);
    signIn($this->clientOwner);
    Livewire::test(Member::class, ['member' => $this->member->fresh()])->call($action)->assertDispatched('error');

    expect($this->member->fresh()->roleInTeam($this->team->id))->toBe('member');
})->with(['makeAdmin', 'makeOwner']);

it('invites someone already limited', function () {
    signIn($this->platformOwner);
    Livewire::test(InviteLink::class)
        ->set('email', 'nueva@example.com')->set('role', 'member')
        ->set('limitEnvironments', true)->set('environmentIds', [$this->contagp['environment']->id])
        ->call('viaLink')->assertHasNoErrors();
    $attributes = app(AdminCreationQuota::class)->attributesForAcceptedInvitation(
        TeamInvitation::query()->where('email', 'nueva@example.com')->firstOrFail()
    );
    $invited = User::factory()->create();
    $invited->teams()->attach($this->team->id, $attributes);

    expect(EnvironmentAccess::restrictions($invited->fresh()))->toBe([$this->team->id => [$this->contagp['environment']->id]]);
});

it('ignores a limit sent by a client owner when inviting', function () {
    signIn($this->clientOwner);
    Livewire::test(InviteLink::class)
        ->set('email', 'otra@example.com')->set('role', 'member')
        ->set('limitEnvironments', true)->set('environmentIds', [$this->contagp['environment']->id])
        ->call('viaLink');

    expect(TeamInvitation::query()->where('email', 'otra@example.com')->first()?->membership['environment_ids'] ?? null)->toBeNull();
});
