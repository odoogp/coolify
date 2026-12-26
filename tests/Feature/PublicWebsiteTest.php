<?php

use App\Livewire\Server\New\ByIp;
use App\Livewire\Settings\Index;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Support\PublicWebsite;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Once;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array', 'session.driver' => 'array']);
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create([
        'id' => 0,
        'fqdn' => 'https://panel.example.com',
        'public_website_url' => 'https://www.example.com',
        'is_registration_enabled' => false,
    ]));
    $this->root = Team::find(0) ?? Team::factory()->create(['id' => 0]);
    $this->owner = User::factory()->create();
    $this->owner->teams()->attach(0, ['role' => 'owner']);
    Once::flush();
});

function setPublicWebsite(?string $url): void
{
    InstanceSettings::query()->whereKey(0)->update(['public_website_url' => $url]);
    Once::flush();
}

it('sends a signed-out visitor of the bare address to the website', function () {
    $this->get('/')->assertRedirect('https://www.example.com');
});

it('keeps the login for everything that is not a plain visit', function (string $path, array $headers) {
    $this->get($path, $headers)->assertRedirect(route('login'));
})->with([
    'a deep link' => ['/projects', []],
    'the installed app' => ['/?app=1', []],
    'an in-panel navigation' => ['/', ['X-Livewire-Navigate' => '1']],
]);

it('keeps the login when the website is missing or is the panel itself', function (?string $url) {
    setPublicWebsite($url);

    $this->get('/')->assertRedirect(route('login'));
})->with([null, '', 'https://panel.example.com', 'javascript:alert(1)']);

it('ends on the login after signing out', function () {
    $this->actingAs($this->owner)->post('/logout')->assertRedirect('/login');
});

it('sells through the plans when free registration is closed', function () {
    $this->get('/register')->assertRedirect('https://www.example.com/#planes');
    $this->get('/login')->assertOk()->assertSee('https://www.example.com/#planes', false)->assertDontSee('href="/register"', false);

    setPublicWebsite(null);

    $this->get('/register')->assertRedirect(route('login'));
});

it('saves the website and refuses the panel address', function () {
    Server::factory()->create(['id' => 0, 'team_id' => 0]);
    InstanceSettings::query()->whereKey(0)->update(['is_dns_validation_enabled' => false]);
    Once::flush();
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->root]);

    Livewire::test(Index::class)
        ->assertSet('public_website_url', 'https://www.example.com')
        ->set('public_website_url', 'https://panel.example.com/')
        ->call('submit')
        ->assertHasErrors('public_website_url')
        ->set('public_website_url', 'not a url')
        ->call('submit')
        ->assertDispatched('error');

    expect(InstanceSettings::find(0)->public_website_url)->toBe('https://www.example.com');

    Livewire::test(Index::class)
        ->set('public_website_url', 'https://site.example.com')
        ->call('instantSave');

    expect(InstanceSettings::find(0)->public_website_url)->toBe('https://site.example.com');
});

it('offers to install the app from the user menu, never on the login', function () {
    $this->get('/login')->assertOk()->assertDontSee('data-install-app', false);

    Server::factory()->create(['id' => 0, 'team_id' => 0]);
    $this->root->update(['show_boarding' => false]);
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->root]);

    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder(['data-install-app', __('Install the app'), __('Documentation')], false)
        ->assertSee('beforeinstallprompt', false)
        ->assertSee('data-install-app-steps', false)
        ->assertSee(__('Choose Add to Home Screen'));
});

it('sends the documentation link to the guide on the website', function () {
    Server::factory()->create(['id' => 0, 'team_id' => 0]);
    $this->root->update(['show_boarding' => false]);
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->root]);

    $this->get('/')->assertOk()->assertSee('href="https://www.example.com/guia/"', false);

    expect(PublicWebsite::guideUrl('servidor'))->toBe('https://www.example.com/guia/#servidor');
});

it('keeps the upstream documentation when there is no website', function () {
    setPublicWebsite(null);

    expect(PublicWebsite::guideUrl())->toBe('https://coolify.io/docs');
});

it('warns that the server must be empty before connecting it', function () {
    $this->actingAs($this->owner);
    session(['currentTeam' => $this->root]);

    Livewire::test(ByIp::class, ['private_keys' => collect(), 'limit_reached' => false])
        ->assertSee(__('The server must be new and empty.'))
        ->assertSee('https://www.example.com/guia/#servidor', false);
});
