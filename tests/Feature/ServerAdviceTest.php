<?php

use App\Jobs\SuggestServersJob;
use App\Livewire\GpshNoticeBell;
use App\Livewire\Notifications\Center;
use App\Models\GetOdooPlan;
use App\Models\GetOdooServerOffer;
use App\Models\GpshNotice;
use App\Models\GpshNoticeSetting;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Support\GpshNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('constants.coolify.self_hosted', true);
    if (! InstanceSettings::query()->whereKey(0)->exists()) {
        InstanceSettings::forceCreate(['id' => 0]);
    }
    $this->root = Team::query()->find(0) ?? Team::factory()->create(['id' => 0, 'name' => 'Root']);
    $this->offer = GetOdooServerOffer::query()->create([
        'hetzner_type_id' => 22, 'name' => 'cx22', 'description' => 'CX22', 'cores' => 2, 'memory' => 4, 'disk' => 40,
        'architecture' => 'x86', 'monthly_price' => 10, 'location' => 'fsn1',
        'locations' => [['location' => 'fsn1', 'monthly' => 10]], 'available_for_admins' => true, 'in_stock' => true,
    ]);
    $this->plan = GetOdooPlan::query()->create([
        'name' => 'Inicio', 'price' => 50, 'currency' => 'USD', 'is_active' => true, 'is_rest_of_world' => true, 'max_servers' => 2,
    ]);
    $this->team = Team::factory()->create();
    $this->team->forceFill(['getodoo_plan_id' => $this->plan->id, 'created_at' => now()->subDays(5)])->save();
    $this->buyer = User::factory()->create();
    $this->team->members()->attach($this->buyer->id, ['role' => 'owner', 'can_add_servers' => true]);
});

function adviceServer(Team $team, array $attributes = []): Server
{
    return Server::factory()->create([
        'team_id' => $team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $team->id])->id,
        ...$attributes,
    ]);
}

function adviceCount(): int
{
    (new SuggestServersJob)->handle();

    return GpshNotice::query()->where('kind', 'advice')->count();
}

it('suggests a server now and then, with a different tip each time', function () {
    expect(adviceCount())->toBe(1)->and(adviceCount())->toBe(1);

    $first = GpshNotice::query()->where('kind', 'advice')->sole();
    expect($first->team_id)->toBe($this->team->id)
        ->and($first->body)->toContain('$')
        ->and($first->href())->toBe(route('server.create.type', ['type' => 'getodoo']));

    $this->travel(15)->days();
    GpshNotice::query()->delete();
    expect(adviceCount())->toBe(1)
        ->and(GpshNotice::query()->sole()->title)->not->toBe($first->title);
});

it('stays quiet when the tip would not help', function (string $case) {
    match ($case) {
        'nothing to sell' => $this->offer->update(['available_for_admins' => false]),
        'already bought one' => adviceServer($this->team, ['getodoo_offer_id' => $this->offer->id]),
        'no room in the plan' => [$this->plan->update(['max_servers' => 1]), adviceServer($this->team)],
        'invoice overdue' => $this->team->update(['getodoo_plan_paid_until' => now()->subDays(3)]),
        'just arrived' => $this->team->forceFill(['created_at' => now()])->save(),
        'turned off by the owner' => GpshNoticeSetting::current()->update(['advice' => false]),
    };

    expect(adviceCount())->toBe(0);
})->with(['nothing to sell', 'already bought one', 'no room in the plan', 'invoice overdue', 'just arrived', 'turned off by the owner']);

it('shows the tip only to who can buy', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $owner = User::factory()->create();
    $this->root->members()->attach($owner->id, ['role' => 'owner']);
    adviceCount();

    expect(GpshNotices::forUser($this->buyer)->count())->toBe(1)
        ->and(GpshNotices::forUser($member)->count())->toBe(0)
        ->and(GpshNotices::forUser($owner)->count())->toBe(0);

    $this->actingAs($this->buyer);
    session(['currentTeam' => $this->team]);
    Livewire::test(GpshNoticeBell::class)->assertSee(__('See servers'));
});

it('lets the instance owner choose how often', function () {
    $owner = User::factory()->create();
    $this->root->members()->attach($owner->id, ['role' => 'owner']);
    $this->actingAs($owner);
    session(['currentTeam' => $this->root]);

    Livewire::test(Center::class)
        ->assertSet('adviceEveryDays', 14)
        ->set('adviceEveryDays', 3)->call('saveSettings')->assertHasErrors('adviceEveryDays')
        ->set('adviceEveryDays', 30)->set('showAdvice', false)->call('saveSettings')->assertHasNoErrors();

    expect(GpshNoticeSetting::current()->advice_every_days)->toBe(30)
        ->and(GpshNoticeSetting::current()->advice)->toBeFalse();
});
