<?php

use App\Events\ServiceStatusChanged;
use App\Livewire\Project\Show;
use App\Models\InstanceSettings;
use App\Models\OdooEnvironmentBranch;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    Cache::flush();
    seedOdooComposeVersions(['20']);

    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id, 'created_by' => $this->user->id]);
    $this->profile = $this->project->enableOdoo('20');
    $this->environment = $this->project->productionEnvironment();
});

function environmentRow(mixed $component, string $uuid): array
{
    return collect($component->get('environmentPayload'))->firstWhere('uuid', $uuid);
}

it('shows the repository the environment branch belongs to', function () {
    $this->profile->update(['git_repository' => 'acme/odoo-addons']);
    OdooEnvironmentBranch::query()->create([
        'environment_id' => $this->environment->id,
        'git_branch' => 'main',
        'status' => 'idle',
    ]);

    $component = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid]);

    expect(environmentRow($component, $this->environment->uuid))
        ->repository->toBe('acme/odoo-addons')
        ->branch->toBe('main');
});

it('prefers the environment repository and normalizes GitHub urls', function () {
    $this->profile->update(['git_repository' => 'acme/odoo-addons']);
    OdooEnvironmentBranch::query()->create([
        'environment_id' => $this->environment->id,
        'git_branch' => 'main',
        'git_repository' => 'https://github.com/acme/client-addons.git',
        'status' => 'idle',
    ]);

    $component = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid]);

    expect(environmentRow($component, $this->environment->uuid)['repository'])->toBe('acme/client-addons');
});

it('keeps polling while a branch is updating after a push', function () {
    $branch = OdooEnvironmentBranch::query()->create([
        'environment_id' => $this->environment->id,
        'git_branch' => 'main',
        'status' => 'updating',
    ]);

    $component = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid])
        ->assertSet('environmentsBusy', true);

    $branch->update(['status' => 'idle']);

    $component->call('refreshCloneProgress')
        ->assertSet('environmentsBusy', false);
});

it('listens to team status events so builds refresh the list', function () {
    $component = Livewire::test(Show::class, ['project_uuid' => $this->project->uuid]);

    expect($component->instance()->getListeners())
        ->toHaveKey("echo-private:team.{$this->team->id},ServiceStatusChanged", 'refreshCloneProgress');
});

it('broadcasts to the team when a branch status changes', function () {
    $branch = OdooEnvironmentBranch::query()->create([
        'environment_id' => $this->environment->id,
        'git_branch' => 'main',
        'status' => 'idle',
    ]);

    Event::fake([ServiceStatusChanged::class]);

    $branch->update(['status' => 'updating']);
    $branch->update(['domain' => 'odoo.example.test']);

    Event::assertDispatchedTimes(ServiceStatusChanged::class, 1);
    Event::assertDispatched(ServiceStatusChanged::class, fn (ServiceStatusChanged $event): bool => $event->teamId === $this->team->id);
});
