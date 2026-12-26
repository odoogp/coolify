<?php

use App\Livewire\GetOdoo\PlanSignup;
use App\Livewire\Settings\Captcha;
use App\Models\GetOdooPlan;
use App\Models\GetOdooPlanSignup;
use App\Models\InstanceSettings;
use App\Models\Team;
use App\Models\User;
use App\Services\Turnstile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::query()->find(0) ?? InstanceSettings::forceCreate(['id' => 0]);
    $this->team = Team::find(0) ?? Team::factory()->create(['id' => 0]);
    $this->owner = User::factory()->create(['password' => Hash::make('password')]);
    $this->owner->teams()->attach($this->team, ['role' => 'owner']);

    $this->turnOn = fn () => instanceSettings()->update(['turnstile_site_key' => 'site-key', 'turnstile_secret_key' => 'secret-key']);
    $this->answer = fn (array $body) => Http::fake(['challenges.cloudflare.com/*' => Http::response($body)]);
    $this->login = fn (array $extra = []) => $this->from('/login')->post('/login', [
        'email' => $this->owner->email, 'password' => 'password', ...$extra,
    ]);
});

it('changes nothing until the keys are saved', function () {
    Http::fake();
    $this->get('/login')->assertOk()->assertDontSee('challenges.cloudflare.com');
    ($this->login)()->assertSessionHasNoErrors();

    $this->assertAuthenticated();
    Http::assertNothingSent();
});

it('stops a login without the check even with the right password', function () {
    ($this->turnOn)();
    ($this->answer)(['success' => false, 'error-codes' => ['invalid-input-response']]);

    $this->get('/login')->assertOk()->assertSee('challenges.cloudflare.com')->assertSee('site-key')->assertDontSee('secret-key');
    ($this->login)()->assertSessionHasErrors('captcha');
    ($this->login)([Turnstile::FIELD => 'fake'])->assertSessionHasErrors('captcha');
    $this->assertGuest();
});

it('lets a person who passed in, asking Cloudflare only once', function () {
    ($this->turnOn)();
    ($this->answer)(['success' => true]);

    ($this->login)([Turnstile::FIELD => 'good'])->assertSessionHasNoErrors();
    $this->assertAuthenticated();
    Http::assertSentCount(1);
});

it('does not lock anybody out when Cloudflare or the saved key fails', function (mixed $response) {
    ($this->turnOn)();
    Http::fake(['challenges.cloudflare.com/*' => $response]);

    ($this->login)([Turnstile::FIELD => 'any'])->assertSessionHasNoErrors();
    $this->assertAuthenticated();
})->with([
    'down' => fn () => Http::response('', 503),
    'secret revoked' => fn () => Http::response(['success' => false, 'error-codes' => ['invalid-input-secret']]),
]);

it('stops a plan purchase without the check before creating anything', function () {
    ($this->turnOn)();
    ($this->answer)(['success' => false, 'error-codes' => ['invalid-input-response']]);
    $plan = GetOdooPlan::query()->create(['name' => 'Inicial', 'price' => 0, 'is_active' => true]);

    Livewire::test(PlanSignup::class, ['plan' => $plan->uuid])
        ->assertSeeHtml('challenges.cloudflare.com')
        ->set('name', 'Ana')->set('organization', 'Acme')->set('email', 'ana@example.com')
        ->set('birthDate', '1990-01-01')->set('password', 'Passw0rd!x')->set('password_confirmation', 'Passw0rd!x')
        ->set('acceptedTerms', true)
        ->call('register')
        ->assertHasErrors('captcha')
        ->assertDispatched('captcha-reset');

    expect(User::query()->where('email', 'ana@example.com')->exists())->toBeFalse()
        ->and(GetOdooPlanSignup::query()->count())->toBe(0);
});

it('saves the keys only after the owner passes with them', function () {
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);
    $this->get(route('settings.captcha'))->assertOk();

    Http::fakeSequence('challenges.cloudflare.com/*')
        ->push(['success' => false, 'error-codes' => ['invalid-input-secret']])
        ->push(['success' => true]);

    $page = Livewire::test(Captcha::class)->set('siteKey', ' new-site ')->set('secretKey', 'new-secret')->call('test')->assertSet('testing', true);
    expect(app(Turnstile::class)->enabled())->toBeFalse();

    $page->call('activate', 'token')->assertHasErrors('secretKey');
    expect(app(Turnstile::class)->enabled())->toBeFalse();

    $page->call('test')->call('activate', 'token')->assertHasNoErrors()->assertSet('secretKey', '');
    expect(app(Turnstile::class)->siteKey())->toBe('new-site')
        ->and(DB::table('instance_settings')->value('turnstile_secret_key'))->not->toContain('new-secret');

    Livewire::test(Captcha::class)->assertSet('siteKey', 'new-site')->assertSet('secretKey', '')->call('disable');
    expect(app(Turnstile::class)->enabled())->toBeFalse();
});

it('keeps clients away from the keys', function () {
    $team = Team::factory()->create();
    $client = User::factory()->create();
    $client->teams()->attach($team, ['role' => 'owner']);
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->team]);
    $page = Livewire::test(Captcha::class);

    $this->actingAs($client);
    session(['currentTeam' => $team]);

    $page->call('disable')->assertForbidden();
});

it('sends a client who opens the keys page to the dashboard', function () {
    $team = Team::factory()->create();
    $client = User::factory()->create();
    $client->teams()->attach($team, ['role' => 'owner']);
    $this->actingAs($client);
    session(['currentTeam' => $team]);

    $this->get(route('settings.captcha'))->assertRedirect(route('dashboard'));
});

it('protects every page with security headers', function () {
    $this->get('https://localhost/login')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
});
