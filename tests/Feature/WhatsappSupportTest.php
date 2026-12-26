<?php

use App\Livewire\Settings\Whatsapp;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Once;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
    Team::factory()->create(['id' => 0]);
    Once::flush();
});

it('lets the instance owner save the whatsapp support number', function () {
    $owner = User::factory()->create();
    $owner->teams()->attach(0, ['role' => 'owner']);
    $this->actingAs($owner);

    Livewire::test(Whatsapp::class)
        ->set('whatsapp_support_number', '+503 7612-0078')
        ->call('submit')
        ->assertHasNoErrors();

    expect(InstanceSettings::find(0)->whatsapp_support_number)->toBe('50376120078');
});

it('keeps an instance admin out of the whatsapp number', function () {
    $admin = User::factory()->create();
    $admin->teams()->attach(0, ['role' => 'admin']);
    $this->actingAs($admin);

    Livewire::test(Whatsapp::class)->assertRedirect(route('dashboard'));
});

it('puts github and whatsapp in the settings menu and channels the chat', function () {
    expect(file_get_contents(resource_path('views/components/settings/layout.blade.php')))
        ->toContain('settings.github')
        ->toContain('settings.whatsapp')
        ->and(file_get_contents(resource_path('views/components/whatsapp-support.blade.php')))->toContain('wa.me')
        ->and(file_get_contents(resource_path('views/components/whatsapp-support.blade.php')))->toContain('Which area do you want to talk about?')
        ->and(file_get_contents(resource_path('views/layouts/app.blade.php')))->toContain('whatsapp-support');
});

it('offers WhatsApp help from the user menu instead of a permanent button', function () {
    Server::factory()->create(['id' => 0, 'team_id' => 0]);
    Team::find(0)->update(['show_boarding' => false]);
    $owner = User::factory()->create();
    $owner->teams()->attach(0, ['role' => 'owner']);
    $this->actingAs($owner);
    session(['currentTeam' => Team::find(0)]);

    $this->get('/')
        ->assertOk()
        ->assertSee(__('Feedback'))
        ->assertDontSee('data-open-support', false);

    InstanceSettings::query()->whereKey(0)->update(['whatsapp_support_number' => '+503 7000-0000']);
    Once::flush();

    $this->get('/')
        ->assertOk()
        ->assertSeeInOrder(['data-support-nudge hidden', __('Do you need help?'), 'https://wa.me/50370000000'], false)
        ->assertSee(__('Request help'))
        ->assertDontSee(__('Feedback'));
});
