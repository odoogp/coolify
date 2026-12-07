<?php

use App\Jobs\SyncOdooRepositoryAccessJob;
use App\Livewire\Boarding\Index;
use App\Livewire\CompleteBirthDate;
use App\Livewire\ForcePasswordReset;
use App\Livewire\Team\InviteLink;
use App\Models\GetOdooPlan;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use App\Support\OdooRepositoryAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Cache::flush();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->updateOrCreate(['id' => 0], ['fqdn' => null, 'is_api_enabled' => true]));

    $this->team = Team::factory()->create();
    $this->owner = User::factory()->create();
    $this->team->members()->attach($this->owner->id, ['role' => 'owner']);

    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);
});

it('refuses a minor birth date when the inviter gives one', function () {
    Livewire::test(InviteLink::class)
        ->set('email', 'kid@example.com')
        ->set('birthDate', now()->subYears(15)->toDateString())
        ->call('viaLink')
        ->assertHasErrors('birthDate');

    expect(User::query()->where('email', 'kid@example.com')->exists())->toBeFalse();
});

it('lets the inviter leave the birth date empty and asks the invited person on first sign-in', function () {
    Livewire::test(InviteLink::class)
        ->set('email', 'later@example.com')
        ->set('birthDate', '')
        ->call('viaLink')
        ->assertHasNoErrors();

    $invited = User::query()->where('email', 'later@example.com')->first();
    expect($invited->needsBirthDate())->toBeTrue()
        ->and(app(OdooRepositoryAccess::class)->canPush($invited, $this->team->id))->toBeFalse();

    $this->actingAs($invited);
    Livewire::test(ForcePasswordReset::class)
        ->assertSet('asksBirthDate', true)
        ->set('password', 'Newpassword1!')
        ->set('password_confirmation', 'Newpassword1!')
        ->set('birth_date', '')
        ->call('submit');
    expect($invited->fresh()->force_password_reset)->toBeTrue()
        ->and($invited->fresh()->birth_date)->toBeNull();
});

it('stores the birth date on the account the invitation creates', function () {
    Livewire::test(InviteLink::class)
        ->set('email', 'adult@example.com')
        ->set('birthDate', '1990-05-10')
        ->call('viaLink')
        ->assertHasNoErrors();

    expect(User::query()->where('email', 'adult@example.com')->first()->birth_date->toDateString())->toBe('1990-05-10');
});

it('fills a missing birth date on an existing account but never overwrites one', function () {
    $withoutDate = User::factory()->withoutBirthDate()->create(['email' => 'nodate@example.com']);
    $withDate = User::factory()->create(['email' => 'dated@example.com', 'birth_date' => '1980-01-01']);

    foreach (['nodate@example.com', 'dated@example.com'] as $email) {
        Livewire::test(InviteLink::class)
            ->set('email', $email)
            ->set('birthDate', '1990-05-10')
            ->call('viaLink')
            ->assertHasNoErrors();
    }

    expect($withoutDate->fresh()->birth_date->toDateString())->toBe('1990-05-10')
        ->and($withDate->fresh()->birth_date->toDateString())->toBe('1980-01-01');
});

it('refuses a minor and accepts an empty birth date when adding people during onboarding', function () {
    $plan = GetOdooPlan::query()->create([
        'name' => 'Welcome plan',
        'price' => 0,
        'currency' => 'USD',
        'is_active' => true,
        'is_rest_of_world' => true,
    ]);
    $team = Team::factory()->create(['getodoo_plan_id' => $plan->id, 'show_boarding' => true]);
    $team->members()->attach($this->owner->id, ['role' => 'owner', 'can_add_servers' => true]);
    Cache::flush();
    $this->actingAs($this->owner->fresh());
    session(['currentTeam' => $team]);

    $component = Livewire::test(Index::class)
        ->set('inviteName', 'Kid')
        ->set('inviteEmail', 'kid@example.com')
        ->set('inviteBirthDate', now()->subYears(12)->toDateString())
        ->call('inviteGetOdooTeammate')
        ->assertHasErrors('inviteBirthDate');
    expect(User::query()->where('email', 'kid@example.com')->exists())->toBeFalse();

    $component->set('inviteName', 'Later')
        ->set('inviteEmail', 'later@example.com')
        ->set('inviteBirthDate', '')
        ->call('inviteGetOdooTeammate')
        ->assertHasNoErrors();
    expect(User::query()->where('email', 'later@example.com')->first()->needsBirthDate())->toBeTrue();

    $component->set('inviteName', 'Kid')
        ->set('inviteEmail', 'kid@example.com');

    $component->set('inviteBirthDate', '1990-05-10')
        ->call('inviteGetOdooTeammate')
        ->assertHasNoErrors();
    expect(User::query()->where('email', 'kid@example.com')->first()->birth_date->toDateString())->toBe('1990-05-10');
});

it('refuses api tokens of accounts without a birth date', function () {
    $member = User::factory()->withoutBirthDate()->create();
    $this->team->members()->attach($member->id, ['role' => 'admin']);
    $token = $member->createToken('read-token', ['read'])->plainTextToken;
    // Only the token speaks for the request, not the owner's browser session.
    auth()->guard('web')->logout();
    auth()->forgetGuards();

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson('/api/v1/projects')
        ->assertStatus(409);

    $member->forceFill(['birth_date' => '1990-05-10'])->save();
    auth()->forgetGuards();

    $this->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson('/api/v1/projects')
        ->assertOk();
});

it('gives no repository access until the birth date is recorded, then syncs it', function () {
    Queue::fake();
    $member = User::factory()->withoutBirthDate()->create();
    $this->team->members()->attach($member->id, ['role' => 'admin']);

    expect(app(OdooRepositoryAccess::class)->canPush($member, $this->team->id))->toBeFalse();

    $this->actingAs($member);
    Livewire::test(CompleteBirthDate::class)
        ->set('birth_date', '1990-05-10')
        ->call('submit');

    expect(app(OdooRepositoryAccess::class)->canPush($member->fresh(), $this->team->id))->toBeTrue();
    Queue::assertPushed(SyncOdooRepositoryAccessJob::class, fn (SyncOdooRepositoryAccessJob $job): bool => $job->userId === $member->id && $job->teamId === $this->team->id);
});
