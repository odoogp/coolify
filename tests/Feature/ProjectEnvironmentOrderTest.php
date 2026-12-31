<?php

use App\Livewire\Project\Show as ProjectShow;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\ProjectEnvironmentOrder;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();

    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));

    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);

    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->project = Project::factory()->create(['team_id' => $this->team->id]);
    $this->project->environments()->create(['name' => 'staging']);
    $this->project->environments()->create(['name' => 'qa']);
    $this->uuids = $this->project->environments()->orderBy('id')->pluck('uuid')->all();
});

test('saving the order keeps only this project environments, per user', function () {
    $foreign = Project::factory()->create(['team_id' => $this->team->id])->environments()->firstOrFail()->uuid;
    $wanted = array_reverse($this->uuids);

    Livewire::test(ProjectShow::class, ['project_uuid' => $this->project->uuid])
        ->call('saveEnvironmentOrder', [...$wanted, $foreign, $wanted[0], 42])
        ->assertSet('environmentOrder', $wanted);

    expect(ProjectEnvironmentOrder::query()->where('user_id', $this->user->id)->where('project_id', $this->project->id)->sole()->environment_uuids)
        ->toBe($wanted);
});

test('the saved order is loaded again and does not leak to other users', function () {
    $wanted = array_reverse($this->uuids);
    ProjectEnvironmentOrder::query()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->project->id,
        'environment_uuids' => $wanted,
    ]);

    Livewire::test(ProjectShow::class, ['project_uuid' => $this->project->uuid])
        ->assertSet('environmentOrder', $wanted);

    $teammate = User::factory()->create();
    $teammate->teams()->attach($this->team, ['role' => 'member']);
    $this->actingAs($teammate);

    Livewire::test(ProjectShow::class, ['project_uuid' => $this->project->uuid])
        ->assertSet('environmentOrder', []);
});

test('an empty or unknown order changes nothing', function () {
    Livewire::test(ProjectShow::class, ['project_uuid' => $this->project->uuid])
        ->call('saveEnvironmentOrder', ['not-an-environment']);

    expect(ProjectEnvironmentOrder::query()->count())->toBe(0);
});

test('the list shows a drag handle and the custom order option', function () {
    Livewire::test(ProjectShow::class, ['project_uuid' => $this->project->uuid])
        ->assertSeeHtml('data-drag-handle')
        ->assertSeeHtml(':data-drag-item="environment.uuid"')
        // The browser's own drag only carries the dots of the handle, not the row.
        ->assertDontSeeHtml('draggable="true"')
        ->assertSeeHtml('startDrag($event, environment.uuid)')
        ->assertSeeHtml("value: 'manual'");
});

test('the drag script reaches Livewire through this.$wire so the order is saved', function () {
    $view = file_get_contents(resource_path('views/livewire/project/show.blade.php'));
    $script = substr($view, strpos($view, 'function projectEnvironments()'));

    expect($script)
        ->toContain('this.$wire.saveEnvironmentOrder(')
        ->and(preg_match('/(?<!this\.)\$wire\.saveEnvironmentOrder\(/', $script))->toBe(0);
});
