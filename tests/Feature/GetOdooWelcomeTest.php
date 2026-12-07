<?php

use App\Livewire\Boarding\Index;
use App\Models\GetOdooPlan;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->updateOrCreate(['id' => 0], ['fqdn' => null]));

    $plan = GetOdooPlan::query()->create([
        'name' => 'Welcome plan',
        'price' => 0,
        'currency' => 'USD',
        'is_active' => true,
        'is_rest_of_world' => true,
        'can_add_servers' => true,
    ]);
    $this->team = Team::factory()->create([
        'getodoo_plan_id' => $plan->id,
        'show_boarding' => true,
    ]);
    $this->owner = User::factory()->create();
    $this->team->members()->attach($this->owner->id, [
        'role' => 'owner',
        'can_add_servers' => true,
    ]);

    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);
});

it('shows the platform name from configuration on the welcome screen', function () {
    instanceSettings()->update(['instance_name' => 'Nube Norte']);

    expect(product_name())->toBe('Nube Norte');

    Livewire::test(Index::class)
        ->assertSee('Welcome to Nube Norte')
        ->assertDontSee('Welcome to getcloud.sh')
        ->assertDontSee('Welcome to getodoo.sh');
});

it('walks a new account from welcome to a project, an invite, and the server step', function () {
    Livewire::test(Index::class)
        ->assertSet('currentState', 'getodoo-welcome')
        ->assertSee('data-scene="boarding-welcome"', false)
        ->assertSee('Create your project')
        ->assertDontSee('What you can do')
        ->assertDontSee('animate-spin')
        ->call('startGetOdooProject')
        ->assertSet('currentState', 'getodoo-project')
        ->set('projectName', 'Acme')
        ->call('createGetOdooProject')
        ->assertSet('currentState', 'getodoo-invite')
        ->assertHasNoErrors()
        ->assertDontSee('animate-spin')
        ->assertSee('Step 3 of 4')
        ->call('createGetOdooProject')
        ->set('inviteName', 'Ana Lopez')
        ->set('inviteEmail', 'Ana@Example.com')
        ->set('inviteBirthDate', '1990-05-10')
        ->set('inviteRole', 'admin')
        ->call('inviteGetOdooTeammate')
        ->assertSet('currentState', 'getodoo-invite')
        ->assertSee('Ana Lopez')
        ->set('inviteName', 'Luis Perez')
        ->set('inviteEmail', 'luis@example.com')
        ->set('inviteBirthDate', '1990-05-10')
        ->set('inviteRole', 'member')
        ->call('inviteGetOdooTeammate')
        ->assertSee('Luis Perez')
        ->assertSee('Ana Lopez')
        ->call('continueToGetOdooServer')
        ->assertSet('currentState', 'getodoo-servers')
        ->assertSee('data-scene="boarding-server"', false)
        ->assertSee('Where will your apps run?')
        ->assertSee('Add a server')
        ->assertSee('Do it later and open my project')
        ->assertDontSee('animate-spin');

    $project = Project::query()->where('team_id', $this->team->id)->where('name', 'Acme')->first();

    expect($project)->not->toBeNull()
        ->and(Project::query()->where('team_id', $this->team->id)->where('name', 'Acme')->count())->toBe(1)
        ->and($project->environments()->where('name', 'production')->exists())->toBeTrue();

    $invitee = User::whereEmail('ana@example.com')->first();

    expect($invitee)->not->toBeNull()
        ->and($invitee->name)->toBe('Ana Lopez')
        ->and($invitee->teams()->where('teams.id', $this->team->id)->first()->pivot->role)->toBe('admin')
        ->and((bool) $invitee->teams()->where('teams.id', $this->team->id)->first()->pivot->can_add_servers)->toBeFalse()
        ->and(TeamInvitation::query()->where('email', 'ana@example.com')->value('role'))->toBe('admin')
        ->and(User::whereEmail('luis@example.com')->first()->teams()->where('teams.id', $this->team->id)->first()->pivot->role)->toBe('member');
});

it('stays on the invite step when the person is incomplete', function () {
    Livewire::test(Index::class)
        ->set('currentState', 'getodoo-invite')
        ->set('inviteName', 'Ana')
        ->set('inviteEmail', '')
        ->call('continueToGetOdooServer')
        ->assertSet('currentState', 'getodoo-invite')
        ->assertHasErrors(['inviteEmail']);
});

it('skips the removed product explanation when that step is in the url', function () {
    Livewire::withQueryParams(['step' => 'getodoo-tour'])
        ->test(Index::class)
        ->assertSet('currentState', 'getodoo-project')
        ->assertDontSee('How :product works');
});

it('ends the assistant inside the project it created instead of an empty dashboard', function () {
    $component = Livewire::test(Index::class)
        ->call('startGetOdooProject')
        ->set('projectName', 'Acme')
        ->call('createGetOdooProject')
        ->call('continueToGetOdooServer');

    $project = Project::query()->where('team_id', $this->team->id)->where('name', 'Acme')->firstOrFail();

    $component->call('finishGetOdooBoarding')
        ->assertRedirect(route('project.show', ['project_uuid' => $project->uuid]));

    expect((bool) $this->team->fresh()->show_boarding)->toBeFalse();
});

it('still opens the project when the page was reloaded during the assistant', function () {
    Livewire::test(Index::class)
        ->call('startGetOdooProject')
        ->set('projectName', 'Acme')
        ->call('createGetOdooProject');

    $project = Project::query()->where('team_id', $this->team->id)->where('name', 'Acme')->firstOrFail();

    Livewire::test(Index::class)
        ->set('currentState', 'getodoo-servers')
        ->call('finishGetOdooBoarding')
        ->assertRedirect(route('project.show', ['project_uuid' => $project->uuid]));
});

it('goes to the dashboard when the assistant is skipped before a project exists', function () {
    Livewire::test(Index::class)
        ->call('finishGetOdooBoarding')
        ->assertRedirect(route('dashboard'));
});

it('moves the camera to a new shot on every step', function () {
    Livewire::test(Index::class)
        ->assertSee('data-scene="boarding-welcome"', false)
        ->call('startGetOdooProject')
        ->assertSee('data-scene="boarding-project"', false)
        ->assertSee('Name your project')
        ->set('projectName', 'Acme')
        ->call('createGetOdooProject')
        ->assertSee('data-scene="boarding-team"', false)
        ->assertSee('Continue without inviting');
});

it('celebrates the arrival with the active plan on the welcome step', function () {
    $js = file_get_contents(resource_path('js/auth-mission.js'));

    Livewire::test(Index::class)
        ->assertSee('data-mission-celebrate', false)
        ->assertSee('Your plan is active')
        ->assertSee('Plan Welcome plan')
        ->call('startGetOdooProject')
        ->assertDontSee('data-mission-celebrate', false);

    expect($js)->toContain('function launchFireworks(shell, card)')
        ->toContain("scene === 'boarding-welcome' && shell.querySelector('[data-mission-celebrate]')");
});
