<?php

use App\Livewire\Boarding\Index as Boarding;
use App\Livewire\Server\Billing;
use App\Livewire\Server\Create;
use App\Livewire\Server\New\ByIp;
use App\Livewire\Settings\GetOdooPlans;
use App\Livewire\Settings\GetOdooPurchases;
use App\Models\GetOdooPlan;
use App\Models\GetOdooServerOffer;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('constants.coolify.self_hosted', true);
    if (! InstanceSettings::query()->whereKey(0)->exists()) {
        InstanceSettings::forceCreate(['id' => 0]);
    }
    $this->root = Team::query()->find(0) ?? Team::factory()->create(['id' => 0, 'name' => 'Root']);
    $this->plan = GetOdooPlan::query()->create([
        'name' => 'Inicio',
        'price' => 50,
        'currency' => 'USD',
        'is_active' => true,
        'is_rest_of_world' => true,
        'can_add_servers' => true,
        'max_servers' => 1,
    ]);
    $this->client = User::factory()->create();
    $this->team = Team::factory()->create(['name' => 'Cliente']);
    $this->team->forceFill(['getodoo_plan_id' => $this->plan->id])->save();
    $this->team->members()->attach($this->client->id, ['role' => 'owner', 'can_add_servers' => true]);
    $this->key = PrivateKey::factory()->create(['team_id' => $this->team->id]);
});

function connectPlanServer(Team $team, PrivateKey $key, array $attributes = []): Server
{
    return Server::factory()->create(['team_id' => $team->id, 'private_key_id' => $key->id, ...$attributes]);
}

function actAsPlanUser($test, User $user, Team $team): void
{
    $test->actingAs($user);
    session(['currentTeam' => $team]);
}

it('counts connected servers against the plan', function () {
    expect(Team::serverLimitReached($this->team))->toBeFalse();

    connectPlanServer($this->team, $this->key);
    $team = $this->team->fresh();

    expect(Team::serverLimitReached($team))->toBeTrue()
        ->and($team->serverOverflow())->toBeFalse()
        ->and($team->connectedServersLabel())->toBe(__(':count of :limit', ['count' => 1, 'limit' => 1]));
});

it('keeps no limit for plans without a number and for the root team', function () {
    $this->plan->update(['max_servers' => null]);
    connectPlanServer($this->team, $this->key);

    expect(Team::serverLimitReached($this->team->fresh()))->toBeFalse()
        ->and(Team::serverLimitReached($this->root))->toBeFalse()
        ->and($this->team->fresh()->connectedServersLabel())->toBe('1');
});

it('stops a client from connecting one server too many', function () {
    connectPlanServer($this->team, $this->key);
    actAsPlanUser($this, $this->client, $this->team);

    Livewire::test(Create::class)->assertSet('limit_reached', true);

    Livewire::test(Create::class, ['selectedType' => 'manual'])
        ->assertSee(__('Your plan allows :limit connected servers and you already use them all.', ['limit' => 1]));

    Livewire::test(ByIp::class, ['private_keys' => collect([$this->key]), 'limit_reached' => false])
        ->set('name', 'segundo')
        ->set('ip', '203.0.113.20')
        ->set('user', 'root')
        ->set('port', 22)
        ->set('private_key_id', $this->key->id)
        ->call('submit')
        ->assertDispatched('error');

    expect(Server::query()->where('team_id', $this->team->id)->count())->toBe(1);
});

it('applies the limit in the first steps assistant', function () {
    connectPlanServer($this->team, $this->key);
    actAsPlanUser($this, $this->client, $this->team);

    Livewire::test(Boarding::class)
        ->set('remoteServerName', 'segundo')
        ->set('remoteServerHost', '203.0.113.21')
        ->set('remoteServerPort', 22)
        ->set('remoteServerUser', 'root')
        ->call('saveServer')
        ->assertHasNoErrors()
        ->assertDispatched('error', __('You have reached the server limit for your subscription.'));

    expect(Server::query()->where('team_id', $this->team->id)->count())->toBe(1);
});

it('applies the limit in the API', function () {
    instanceSettings()->update(['is_api_enabled' => true]);
    connectPlanServer($this->team, $this->key);
    session(['currentTeam' => $this->team]);
    $token = $this->client->createToken('test', ['*'])->plainTextToken;

    $this->withToken($token)->postJson('/api/v1/servers', [
        'name' => 'segundo',
        'ip' => '203.0.113.22',
        'private_key_uuid' => $this->key->uuid,
    ])->assertStatus(400)->assertJson(['message' => 'Server limit reached for your subscription.']);
});

it('lets the instance owner set the number of servers of a plan', function () {
    $owner = User::factory()->create();
    $this->root->members()->attach($owner->id, ['role' => 'owner']);
    actAsPlanUser($this, $owner, $this->root);

    Livewire::test(GetOdooPlans::class)
        ->call('editPlan', $this->plan->id)
        ->assertSet('maxServers', 1)
        ->set('maxServers', '3')
        ->call('savePlan')
        ->assertHasNoErrors();

    expect($this->plan->fresh()->max_servers)->toBe(3)
        ->and($this->plan->fresh()->includedItems()[0])
        ->toBe(['label' => __('Servers you can connect'), 'value' => '3']);
});

it('shows plan and servers apart in both billing screens', function () {
    $offer = GetOdooServerOffer::query()->create([
        'hetzner_type_id' => 22, 'name' => 'cx22', 'description' => 'CX22', 'cores' => 2, 'memory' => 4, 'disk' => 40,
        'architecture' => 'x86', 'monthly_price' => 4.99, 'location' => 'fsn1',
        'locations' => [['location' => 'fsn1', 'monthly' => 4.99]], 'available_for_admins' => true, 'in_stock' => true,
    ]);
    connectPlanServer($this->team, $this->key, ['getodoo_offer_id' => $offer->id, 'getodoo_monthly_price' => 25]);
    $usage = __(':count of :limit', ['count' => 1, 'limit' => 1]);

    actAsPlanUser($this, $this->client, $this->team);
    Livewire::test(Billing::class)->assertSee(__('Connected servers: :usage', ['usage' => $usage]));

    $owner = User::factory()->create();
    $this->root->members()->attach($owner->id, ['role' => 'owner']);
    actAsPlanUser($this, $owner, $this->root);
    Livewire::test(GetOdooPurchases::class)
        ->assertSee($usage)
        ->assertSee(__(':amount apart', ['amount' => '$25.00']))
        ->assertSee(__('Plans :plans + servers :servers', ['plans' => '$50.00', 'servers' => '$25.00']));
});
