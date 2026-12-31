<?php

use App\Livewire\Dashboard;
use App\Models\GetOdooPlan;
use App\Models\InstanceSettings;
use App\Models\OdooBackup;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledDatabaseBackupExecution;
use App\Models\Team;
use App\Models\User;
use App\Support\LastBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-16 12:00:00');
    config(['cache.default' => 'array', 'session.driver' => 'array']);
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    Team::find(0) ?? Team::factory()->create(['id' => 0, 'name' => 'Root Team', 'personal_team' => false]);
    $plan = GetOdooPlan::query()->create([
        'name' => 'Plan Inicio', 'price' => 50, 'currency' => 'USD', 'is_active' => true, 'is_rest_of_world' => true, 'charge_mode' => 'once',
    ]);
    $this->team = Team::factory()->create(['getodoo_plan_id' => $plan->id, 'getodoo_plan_paid_until' => '2026-12-31']);
    $this->owner = User::factory()->create();
    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);
});

function bentoSchedule(Team $team, bool $enabled = true): ScheduledDatabaseBackup
{
    return ScheduledDatabaseBackup::query()->create([
        'team_id' => $team->id, 'enabled' => $enabled, 'frequency' => 'daily',
        'database_type' => 'App\Models\StandalonePostgresql', 'database_id' => 999999,
    ]);
}

function bentoRun(ScheduledDatabaseBackup $schedule, string $status, string $at): void
{
    ScheduledDatabaseBackupExecution::query()->create([
        'scheduled_database_backup_id' => $schedule->id, 'status' => $status, 'finished_at' => $at,
    ]);
}

it('shows projects, plan and backup boxes to the owner', function () {
    Project::query()->create(['name' => 'Floreria', 'team_id' => $this->team->id]);
    bentoRun(bentoSchedule($this->team), 'success', '2026-12-16 07:00:00');

    Livewire::test(Dashboard::class)
        ->assertSeeHtml('data-dashboard-bento')
        ->assertSee('Floreria')
        ->assertSee('Plan Inicio')
        ->assertSee(__('Next payment: :date', ['date' => '31 Dec']))
        ->assertSee('5 hours ago')
        ->assertSee(__('It was saved correctly.'));
});

it('says when the plan expired, even with the team still cached', function () {
    $this->owner->currentTeam();
    $this->team->forceFill(['getodoo_plan_paid_until' => '2026-12-10'])->save();

    Livewire::test(Dashboard::class)->assertSee(__('It expired on :date', ['date' => '10 Dec']));
});

it('does not show the plan to a member', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $this->actingAs($member);
    session(['currentTeam' => $this->team]);

    Livewire::test(Dashboard::class)
        ->assertDontSee('Plan Inicio')
        ->assertSee(__('Last backup'));
});

it('hides plan, servers and backups from a member limited to some environments', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'admin']);
    DB::table('team_user')->where('user_id', $member->id)->where('team_id', $this->team->id)->update(['environment_ids' => json_encode([1])]);
    $this->actingAs($member);
    session(['currentTeam' => $this->team]);

    Livewire::test(Dashboard::class)
        ->assertDontSee('Plan Inicio')
        ->assertDontSee(__('Last backup'))
        ->assertDontSee(__('View servers'));
});

it('puts a failing backup before a newer good one', function () {
    bentoRun(bentoSchedule($this->team), 'failed', '2026-12-15 07:00:00');
    bentoRun(bentoSchedule($this->team), 'success', '2026-12-16 07:00:00');

    expect(LastBackup::for($this->team)['failed'])->toBeTrue();
    Livewire::test(Dashboard::class)->assertSee(__('It failed'));
});

it('forgets a failure once the next run works, the schedule is off, or it is still running', function () {
    $fixed = bentoSchedule($this->team);
    bentoRun($fixed, 'failed', '2026-12-14 07:00:00');
    bentoRun($fixed, 'success', '2026-12-15 07:00:00');
    ScheduledDatabaseBackupExecution::query()->create(['scheduled_database_backup_id' => $fixed->id, 'status' => 'running']);
    bentoRun(bentoSchedule($this->team, enabled: false), 'failed', '2026-12-16 07:00:00');

    $last = LastBackup::for($this->team);

    expect($last['failed'])->toBeFalse()
        ->and($last['at']->toDateString())->toBe('2026-12-15');
});

it('never reads the backups of another team', function () {
    bentoRun(bentoSchedule(Team::factory()->create()), 'success', '2026-12-16 07:00:00');

    expect(LastBackup::for($this->team))->toBeNull();
    Livewire::test(Dashboard::class)->assertSee(__('None yet'));
});

it('counts the backups Odoo keeps in each environment', function () {
    $project = Project::query()->create(['name' => 'Gestion', 'team_id' => $this->team->id]);
    $environment = $project->environments()->first();
    $save = fn (string $status, string $at) => OdooBackup::query()->forceCreate([
        'environment_id' => $environment->id, 'status' => $status, 'kind' => OdooBackup::KIND_AUTOMATIC, 'created_at' => $at,
    ]);

    $save('failed', '2026-12-15 03:00:00');
    $save('complete', '2026-12-16 03:00:00');
    $save('running', '2026-12-16 11:59:00');

    $last = LastBackup::for($this->team);
    expect($last['failed'])->toBeFalse()
        ->and($last['at']->toDateTimeString())->toBe('2026-12-16 03:00:00')
        ->and($last['project']->is($project))->toBeTrue();

    $save('partial', '2026-12-16 11:59:30');
    expect(LastBackup::for($this->team)['failed'])->toBeTrue()
        ->and(LastBackup::for(Team::factory()->create()))->toBeNull();
});

it('greets with the hour of the device, not the hour of the server', function (string $serverTime) {
    $this->travelTo($serverTime);

    $html = Livewire::test(Dashboard::class)->html();

    expect($html)
        ->toContain('new Date().getHours()')
        ->toContain('Good morning')
        ->toContain('Good afternoon')
        ->toContain('Good evening')
        ->toMatch('/<span[^>]*x-text="hour [^"]*">Hello<\/span>/');
})->with(['2026-12-16 08:00:00', '2026-12-16 22:00:00']);
