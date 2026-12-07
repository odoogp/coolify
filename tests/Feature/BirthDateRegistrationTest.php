<?php

use App\Http\Middleware\RequireBirthDate;
use App\Livewire\CompleteBirthDate;
use App\Livewire\ForcePasswordReset;
use App\Models\GetOdooPlan;
use App\Models\InstanceSettings;
use App\Models\User;
use App\Rules\AdultBirthDate;
use App\Services\GetOdoo\OpenGetOdooPlanAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->forceCreate(['id' => 0, 'is_registration_enabled' => true]);
    User::factory()->create(['id' => 0, 'email' => 'root@example.com', 'birth_date' => null]);
});

function birthDateYearsAgo(int $years, int $days = 0): string
{
    return now()->subYears($years)->addDays($days)->toDateString();
}

it('accepts adults and rejects minors, impossible and future dates', function (string $value, bool $passes) {
    $validator = Validator::make(['birth_date' => $value], ['birth_date' => [new AdultBirthDate]]);

    expect($validator->passes())->toBe($passes);
})->with([
    'exactly 18 today' => [fn () => birthDateYearsAgo(18), true],
    'one day short of 18' => [fn () => birthDateYearsAgo(18, 1), false],
    'child' => [fn () => birthDateYearsAgo(10), false],
    'future' => [fn () => birthDateYearsAgo(-1), false],
    'overflowing day' => ['2000-02-31', false],
    'not a date' => ['10/05/1990', false],
    'older than 120' => ['1800-01-01', false],
]);

it('stores the birth date on public registration and refuses a minor', function () {
    RateLimiter::clear('registration:ip:'.sha1('203.0.113.80'));

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.80'])
        ->post('/register', [
            'name' => 'Minor',
            'email' => 'minor@example.com',
            'password' => 'Password1!@',
            'password_confirmation' => 'Password1!@',
            'birth_date' => birthDateYearsAgo(16),
        ])
        ->assertSessionHasErrors('birth_date');
    expect(User::query()->where('email', 'minor@example.com')->exists())->toBeFalse();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.80'])
        ->post('/register', [
            'name' => 'Adult',
            'email' => 'adult@example.com',
            'password' => 'Password1!@',
            'password_confirmation' => 'Password1!@',
            'birth_date' => '1990-05-10',
        ])
        ->assertRedirect();

    $user = User::query()->where('email', 'adult@example.com')->firstOrFail();
    expect($user->birth_date->toDateString())->toBe('1990-05-10')
        ->and($user->needsBirthDate())->toBeFalse()
        ->and($user->toArray())->not->toHaveKey('birth_date');
});

it('opens a plan account with the birth date and fills it on an existing account', function () {
    $plan = GetOdooPlan::query()->create([
        'name' => 'Starter',
        'price' => 0,
        'currency' => 'USD',
        'is_active' => true,
        'is_rest_of_world' => true,
        'max_projects' => 1,
        'max_environments' => 1,
        'max_members' => 1,
        'max_production_branches' => 1,
        'max_staging_branches' => 1,
        'max_services' => 1,
    ]);
    $accounts = app(OpenGetOdooPlanAccount::class);

    $created = $accounts->open('Ana', 'ana@example.com', 'Password1!@', $plan, birthDate: '1985-01-20');
    expect($created->fresh()->birth_date->toDateString())->toBe('1985-01-20');

    $existing = User::factory()->withoutBirthDate()->create(['email' => 'old@example.com']);
    $accounts->open('Old', 'old@example.com', 'Password1!@', $plan, birthDate: '1970-03-03');
    expect($existing->fresh()->birth_date->toDateString())->toBe('1970-03-03');
});

it('asks an invited user for the birth date while setting the password', function () {
    $invited = User::factory()->withoutBirthDate()->create(['force_password_reset' => true]);
    $this->actingAs($invited);

    Livewire::test(ForcePasswordReset::class)
        ->assertSet('asksBirthDate', true)
        ->set('password', 'Newpassword1!')
        ->set('password_confirmation', 'Newpassword1!')
        ->set('birth_date', birthDateYearsAgo(15))
        ->call('submit')
        ->assertDispatched('error', __('You must be at least :age years old to use :product.', ['age' => 18, 'product' => product_name()]));
    expect($invited->fresh()->force_password_reset)->toBeTrue();

    Livewire::test(ForcePasswordReset::class)
        ->set('password', 'Newpassword1!')
        ->set('password_confirmation', 'Newpassword1!')
        ->set('birth_date', '1992-07-14')
        ->call('submit')
        ->assertRedirect(route('dashboard'));

    expect($invited->fresh()->birth_date->toDateString())->toBe('1992-07-14')
        ->and($invited->fresh()->force_password_reset)->toBeFalse();
});

it('sends an existing account without a birth date to complete it, but never the root', function () {
    $this->withMiddleware([RequireBirthDate::class]);

    $existing = User::factory()->withoutBirthDate()->create();
    $this->actingAs($existing)->get(route('dashboard'))->assertRedirect(route('auth.birth-date'));
    $this->actingAs($existing)->getJson(route('dashboard'))->assertStatus(409);

    expect(User::query()->findOrFail(0)->needsBirthDate())->toBeFalse()
        ->and($existing->needsBirthDate())->toBeTrue();
});

it('lets an adult finish the birth date screen and keeps a minor out', function () {
    $existing = User::factory()->withoutBirthDate()->create();
    $this->actingAs($existing);

    Livewire::test(CompleteBirthDate::class)
        ->set('birth_date', birthDateYearsAgo(17))
        ->call('submit')
        ->assertHasErrors('birth_date');
    expect($existing->fresh()->needsBirthDate())->toBeTrue();

    Livewire::test(CompleteBirthDate::class)
        ->set('birth_date', '1980-12-01')
        ->call('submit')
        ->assertRedirect(route('dashboard'));
    expect($existing->fresh()->age())->toBeGreaterThanOrEqual(18);
});
