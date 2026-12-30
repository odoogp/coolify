<?php

use App\Jobs\RemindPlanRenewalsJob;
use App\Livewire\PlanRenewalPrompt;
use App\Models\GetOdooPlan;
use App\Models\GpshNotice;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use App\Notifications\TransactionalEmails\PlanRenewalReminder;
use App\Support\GetOdooPlanBilling;
use App\Support\PlanRenewal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-16 12:00:00');
    config(['cache.default' => 'array', 'session.driver' => 'array', 'constants.coolify.self_hosted' => true]);
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    Team::find(0) ?? Team::factory()->create(['id' => 0, 'name' => 'Root Team', 'personal_team' => false]);
    instanceSettings()->update([
        'n1co_secret' => 'secret-n1co', 'n1co_webhook_secret' => 'whsec-n1co', 'n1co_sandbox' => true, 'n1co_charges' => true,
        'n1co_location_id' => 578, 'n1co_client_id' => 'client-n1co', 'n1co_client_secret' => 'client-secret-n1co',
    ]);
    Http::preventStrayRequests();
    Notification::fake();
    $plan = GetOdooPlan::query()->create([
        'name' => 'Inicio', 'price' => 50, 'currency' => 'USD', 'is_active' => true, 'is_rest_of_world' => true, 'charge_mode' => 'once',
    ]);
    $this->team = Team::factory()->create(['getodoo_plan_id' => $plan->id, 'getodoo_plan_paid_until' => '2026-12-31']);
    $this->buyer = User::factory()->create();
    $this->team->members()->attach($this->buyer->id, ['role' => 'owner']);
    $this->actingAs($this->buyer);
    session(['currentTeam' => $this->team]);
});

it('knows what to ask at each moment of the month', function (string $today, array $team, ?string $stage) {
    $this->travelTo($today.' 12:00:00');
    $this->team->forceFill($team)->save();

    expect(PlanRenewal::stage($this->team->fresh()))->toBe($stage);
})->with([
    'just started' => ['2026-12-05', [], null],
    'half a month' => ['2026-12-16', [], 'halfway'],
    'half a month, answered' => ['2026-12-18', ['plan_checkin_at' => '2026-12-16'], null],
    'last week' => ['2026-12-24', ['plan_checkin_at' => '2026-12-16'], 'due_soon'],
    'last day' => ['2026-12-31', [], 'due_soon'],
    'ended' => ['2027-01-01', [], 'overdue'],
    'accepted, still paid' => ['2026-12-24', ['getodoo_plan_billing_preference' => 'recurring'], null],
    'accepted, card missing' => ['2026-12-31', ['getodoo_plan_billing_preference' => 'recurring'], 'needs_card'],
    'already charged by itself' => ['2026-12-31', ['getodoo_plan_billing_preference' => 'recurring', 'n1co_subscription_status' => 'active'], null],
]);

it('turns a yes into a monthly plan without charging today', function () {
    Livewire::test(PlanRenewalPrompt::class)
        ->assertSee(__('Is GetCloud being useful to you?'))
        ->call('useful')
        ->assertSee(__('Make it monthly'))
        ->call('makeMonthly')
        ->assertDontSee(__('Make it monthly'));

    $team = $this->team->fresh();
    expect($team->prefersPlanRecurringBilling())->toBeTrue()
        ->and($team->getodoo_plan_recurring_starts_at->toDateString())->toBe('2026-12-31')
        ->and($team->getodooPlanOrders()->count())->toBe(0);

    $this->travelTo('2026-12-31 09:00:00');
    expect(GetOdooPlanBilling::chargeModeForRenewal($team))->toBe('subscription');
    Livewire::test(PlanRenewalPrompt::class)->assertSee(__('Add my card'));
});

it('tells the owner when it is not useful yet and asks only once', function () {
    Livewire::test(PlanRenewalPrompt::class)->call('notYet')->assertSee(__('Thank you for telling us'))->call('notYet');

    expect(GpshNotice::query()->where('audience', 'owner')->count())->toBe(1);
    Livewire::test(PlanRenewalPrompt::class)->assertDontSee(__('Is GetCloud being useful to you?'));
});

it('can be closed and comes back for the next moment', function () {
    $this->travelTo('2026-12-26 12:00:00');
    Livewire::test(PlanRenewalPrompt::class)->assertSee(__('Pay only one month'))->call('close')->assertDontSee(__('Pay only one month'));

    $this->travelTo('2027-01-01 12:00:00');
    Livewire::test(PlanRenewalPrompt::class)->assertSee(__('Pay only one month'));
});

it('does not ask members who cannot pay', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $this->actingAs($member);
    session(['currentTeam' => $this->team]);

    Livewire::test(PlanRenewalPrompt::class)
        ->assertDontSee(__('Is GetCloud being useful to you?'))
        ->call('makeMonthly')->assertForbidden();
    expect($this->team->fresh()->prefersPlanRecurringBilling())->toBeFalse();
});

it('reminds once per moment, with an email near the end', function () {
    $remind = fn () => (new RemindPlanRenewalsJob)->handle();
    $remind();
    $remind();
    expect(GpshNotice::query()->count())->toBe(1);
    Notification::assertNothingSent();

    $this->travelTo('2026-12-25 09:00:00');
    $remind();
    $remind();
    expect(GpshNotice::query()->count())->toBe(2);
    Notification::assertSentToTimes($this->buyer, PlanRenewalReminder::class, 1);

    $html = (string) (new PlanRenewalReminder('t', 'cuerpo'))->toMail()->render();
    expect($html)->toContain('cuerpo')->toContain(route('server.billing'));
});

it('does not write to somebody whose plan ended long ago', function () {
    $this->travelTo('2027-02-10 09:00:00');
    (new RemindPlanRenewalsJob)->handle();

    expect(GpshNotice::query()->count())->toBe(0);
    Notification::assertNothingSent();
});
