<?php

use App\Livewire\Dashboard;
use App\Livewire\Server\Capacity;
use App\Livewire\Server\Show;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Services\ServerCapacity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    Cache::flush();
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    $this->server->settings->update(['is_reachable' => true, 'is_usable' => true, 'is_metrics_enabled' => false]);
    $this->server->refresh();
});

function capacityHostOutput(): string
{
    return implode("\n", [
        'cpu  100 0 100 800 0 0 0 0 0 0',
        'cpu0 50 0 50 400 0 0 0 0 0 0',
        'cpu1 50 0 50 400 0 0 0 0 0 0',
        'cpu  130 0 110 850 10 0 0 0 0 0',
        'cpu0 65 0 55 425 5 0 0 0 0 0',
        'cpu1 65 0 55 425 5 0 0 0 0 0',
        'MemTotal:        8388608 kB',
        'MemFree:          500000 kB',
        'MemAvailable:    2097152 kB',
        'Filesystem     1024-blocks     Used Available Capacity Mounted on',
        '/dev/sda1        104857600 83886080  15728640      85% /',
    ]);
}

it('works out what is used and what is left from the host output', function () {
    $capacity = app(ServerCapacity::class)->parse(capacityHostOutput());

    expect($capacity['cpu'])->toBe(['percent' => 40.0, 'cores' => 2])
        ->and($capacity['memory']['percent'])->toBe(75.0)
        ->and($capacity['memory']['free'])->toBe(2097152 * 1024)
        ->and($capacity['storage']['percent'])->toBe(84.2)
        ->and($capacity['storage']['free'])->toBe(15728640 * 1024);
});

it('returns nothing when the server does not answer', function () {
    expect(app(ServerCapacity::class)->parse(''))->toBeNull();
});

it('keeps every command valid for a non-root ssh user', function () {
    $commands = parseCommandsByLineForSudo(collect(app(ServerCapacity::class)->commands(sampleCpu: true)), $this->server);

    expect($commands)->toBe([
        'sudo cat /proc/stat', 'sudo sleep 1', 'sudo cat /proc/stat', 'sudo cat /proc/meminfo', 'sudo df -Pk /',
    ]);
});

it('uses the latest cpu reading from sentinel when metrics are on', function () {
    $this->server->settings->update(['is_metrics_enabled' => true]);
    Process::fake(fn ($process) => str(is_array($process->command) ? implode(' ', $process->command) : $process->command)->contains('coolify-sentinel')
        ? Process::result('[{"time":"1","percent":"10"},{"time":"2","percent":"63.4"}]')
        : Process::result(capacityHostOutput()));

    expect(app(ServerCapacity::class)->read($this->server->refresh())['cpu']['percent'])->toBe(63.4);
});

it('reads cpu from the host when sentinel does not answer', function () {
    $this->server->settings->update(['is_metrics_enabled' => true]);
    Process::fake(fn ($process) => str(is_array($process->command) ? implode(' ', $process->command) : $process->command)->contains('coolify-sentinel')
        ? Process::result('')
        : Process::result(capacityHostOutput()));

    expect(app(ServerCapacity::class)->read($this->server->refresh())['cpu']['percent'])->toBe(40.0);
});

it('shows the three meters and reuses the reading for a while', function () {
    Process::fake(['*' => Process::result(capacityHostOutput())]);

    Livewire::test(Capacity::class, ['server' => $this->server])
        ->call('loadCapacity')
        ->assertSeeText('Storage')
        ->assertSeeText('15 GB free of 100 GB')
        ->assertSeeText('Running low')
        ->assertSeeText('60% free, 2 cores')
        ->assertSeeText('2 GB free of 8 GB');

    Process::fake(['*' => Process::result('')]);
    Livewire::test(Capacity::class, ['server' => $this->server])->assertSeeText('15 GB free of 100 GB');
});

it('says so when the reading fails', function () {
    Process::fake(['*' => Process::result('')]);

    Livewire::test(Capacity::class, ['server' => $this->server])
        ->call('loadCapacity')
        ->assertSeeText('We could not read this server right now');
});

it('does not show the capacity of another team server', function () {
    $otherTeam = Team::factory()->create();
    $otherServer = Server::factory()->create([
        'team_id' => $otherTeam->id,
        'private_key_id' => $this->server->private_key_id,
    ]);

    Livewire::test(Capacity::class, ['server' => $otherServer])->assertForbidden();
});

it('appears in the server overview and on home only for connected servers', function () {
    Livewire::test(Show::class, ['server_uuid' => $this->server->uuid])->assertSeeLivewire(Capacity::class);
    Livewire::test(Dashboard::class)->assertSeeHtml('data-capacity-widget')->assertSeeLivewire(Capacity::class);

    $this->server->settings->update(['is_reachable' => false]);
    Livewire::test(Show::class, ['server_uuid' => $this->server->uuid])->assertDontSeeLivewire(Capacity::class);
});
