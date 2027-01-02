<?php

use App\Livewire\Upgrade;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('initializes latest version during mount from cached versions data', function () {
    config(['constants.coolify.version' => '4.0.0-beta.998']);
    InstanceSettings::forceCreate([
        'id' => 0,
        'new_version_available' => true,
    ]);

    Cache::shouldReceive('remember')
        ->once()
        ->with('coolify:versions:all', 3600, Mockery::type(Closure::class))
        ->andReturn([
            'coolify' => [
                'v4' => [
                    'version' => '4.0.0-beta.999',
                ],
            ],
        ]);

    Livewire::test(Upgrade::class)
        ->assertSet('currentVersion', '4.0.0-beta.998')
        ->assertSet('latestVersion', '4.0.0-beta.999')
        ->assertSet('isUpgradeAvailable', true)
        ->assertSee('4.0.0-beta.998')
        ->assertSee('4.0.0-beta.999');
});

it('lets an instance admin read the upgrade while a client team is selected', function () {
    InstanceSettings::forceCreate(['id' => 0]);
    $root = Team::factory()->create(['id' => 0]);
    $client = Team::factory()->create();
    $admin = User::factory()->create();
    $admin->teams()->attach($root, ['role' => 'owner']);
    $admin->teams()->attach($client, ['role' => 'admin']);
    $member = User::factory()->create();
    $member->teams()->attach($client, ['role' => 'member']);
    session(['currentTeam' => $client]);

    expect(Livewire::actingAs($admin)->test(Upgrade::class)->instance()->canReadUpgrade())->toBeTrue()
        ->and(Livewire::actingAs($member)->test(Upgrade::class)->instance()->canReadUpgrade())->toBeFalse();

    expect(file_get_contents(base_path('scripts/upgrade-local.sh')))
        ->toContain('write_status "2" "Pulling ${BRANCH}"');
});

it('does not highlight the current upgrade stage with the warning yellow accent', function () {
    $progressView = file_get_contents(resource_path('views/components/upgrade-progress.blade.php'));

    expect($progressView)
        ->toContain('bg-neutral-100 text-neutral-900 dark:bg-white/[0.08] dark:text-fg')
        ->not->toContain('dark:text-warning')
        ->not->toContain('dark:bg-warning');
});

it('uses a current-color spinner on upgrade stages instead of the brand purple loader', function () {
    $progressView = file_get_contents(resource_path('views/components/upgrade-progress.blade.php'));
    $appCss = file_get_contents(resource_path('css/app.css'));

    expect($progressView)
        ->toContain('spinner-current')
        ->not->toContain('loading-indicator')
        ->and($appCss)
        ->toContain('.dark .animate-spin.spinner-current')
        ->toContain('html[data-theme="custom"] .animate-spin.spinner-current')
        ->toContain('color: inherit !important;');
});

it('treats a brief upgrade poll miss as a reconnect, not a lost-contact failure', function () {
    $upgradeView = file_get_contents(resource_path('views/livewire/upgrade.blade.php'));

    expect($upgradeView)
        ->toContain('Reconnecting. This is expected during an upgrade...')
        ->not->toContain('Lost contact with Coolify');
});

it('renders the upgrade control in the mobile top bar', function () {
    $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

    expect($layout)
        ->toMatch('/MOBILE TOP BAR[\s\S]*?<livewire:upgrade[^>]*>[\s\S]*?Open sidebar/')
        ->toContain('key="mobile-upgrade"');
});

it('supports a full size update button for settings', function () {
    $upgradeView = file_get_contents(resource_path('views/livewire/upgrade.blade.php'));
    $settingsView = file_get_contents(resource_path('views/livewire/settings/updates.blade.php'));

    expect($upgradeView)
        ->toContain('$fullButton')
        ->toContain('Upgrade now')
        ->and($settingsView)
        ->toContain('Update :name')
        ->toContain(':full-button="true"')
        ->toContain('key="settings-upgrade"');
});

it('uses compact labels that do not depend on desktop sidebar state', function () {
    $upgradeView = file_get_contents(resource_path('views/livewire/upgrade.blade.php'));

    expect($upgradeView)
        ->toContain('Updating')
        ->toContain('Update available')
        ->not->toContain(':class="collapsed');
});

it('falls back to 0.0.0 during mount when cached versions data is unavailable', function () {
    InstanceSettings::forceCreate([
        'id' => 0,
        'new_version_available' => false,
    ]);

    Cache::shouldReceive('remember')
        ->once()
        ->with('coolify:versions:all', 3600, Mockery::type(Closure::class))
        ->andReturn(null);

    Livewire::test(Upgrade::class)
        ->assertSet('latestVersion', '0.0.0');
});

it('clears stale upgrade availability when current version already matches latest version', function () {
    config(['constants.coolify.version' => '4.0.0-beta.999']);
    InstanceSettings::forceCreate([
        'id' => 0,
        'new_version_available' => true,
    ]);

    Cache::shouldReceive('remember')
        ->once()
        ->with('coolify:versions:all', 3600, Mockery::type(Closure::class))
        ->andReturn([
            'coolify' => [
                'v4' => [
                    'version' => '4.0.0-beta.999',
                ],
            ],
        ]);

    Livewire::test(Upgrade::class)
        ->assertSet('latestVersion', '4.0.0-beta.999')
        ->assertSet('isUpgradeAvailable', false);

    expect((bool) InstanceSettings::findOrFail(0)->new_version_available)->toBeFalse();
});

it('clears stale upgrade availability when current version is newer than cached latest version', function () {
    config(['constants.coolify.version' => '4.0.0-beta.1000']);
    InstanceSettings::forceCreate([
        'id' => 0,
        'new_version_available' => true,
    ]);

    Cache::shouldReceive('remember')
        ->once()
        ->with('coolify:versions:all', 3600, Mockery::type(Closure::class))
        ->andReturn([
            'coolify' => [
                'v4' => [
                    'version' => '4.0.0-beta.999',
                ],
            ],
        ]);

    Livewire::test(Upgrade::class)
        ->assertSet('latestVersion', '4.0.0-beta.999')
        ->assertSet('isUpgradeAvailable', false);

    expect((bool) InstanceSettings::findOrFail(0)->new_version_available)->toBeFalse();
});

it('keeps the update steps hidden until they are opened', function () {
    config(['constants.coolify.version' => '4.0.0-beta.998']);
    InstanceSettings::forceCreate([
        'id' => 0,
        'new_version_available' => false,
    ]);
    Cache::shouldReceive('remember')
        ->once()
        ->with('coolify:versions:all', 3600, Mockery::type(Closure::class))
        ->andReturn(null);

    Livewire::test(Upgrade::class)
        ->assertSet('showUpdateSteps', false)
        ->set('updateInProgress', true)
        ->set('currentVersion', '4.0.0-beta.998')
        ->set('latestVersion', '4.0.0-beta.999')
        ->call('toggleUpdateSteps')
        ->assertSet('showUpdateSteps', true)
        ->assertSet('updateInProgress', true)
        ->assertSet('currentVersion', '4.0.0-beta.998')
        ->assertSet('latestVersion', '4.0.0-beta.999')
        ->call('toggleUpdateSteps')
        ->assertSet('showUpdateSteps', false)
        ->assertSet('updateInProgress', true)
        ->assertSet('currentVersion', '4.0.0-beta.998')
        ->assertSet('latestVersion', '4.0.0-beta.999');
});

it('hides the update steps without changing how the upgrade runs', function () {
    $upgradeView = file_get_contents(resource_path('views/livewire/upgrade.blade.php'));
    $progressView = file_get_contents(resource_path('views/components/upgrade-progress.blade.php'));

    expect($upgradeView)
        ->toContain('showUpdateSteps')
        ->toContain('x-show="showUpdateSteps"')
        ->toContain('x-text="currentStatus"')
        ->toContain('async confirmed()')
        ->toContain('await this.$wire.upgrade()')
        ->toContain("route('upgrade.status')")
        ->toContain("route('upgrade.log')")
        ->toContain('Update in progress...')
        ->toContain('Show steps')
        ->toContain('Hide steps')
        ->toContain('Show log')
        ->toContain('Hide log')
        ->toContain('showUpgradeLog')
        ->toContain('upgradeFetch')
        ->not->toContain('upgrade-*.log');

    expect($progressView)
        ->toContain('Preparing update')
        ->toContain('Fetching repository')
        ->toContain('Building image')
        ->toContain('Starting the new version')
        ->not->toContain('Coolify')
        ->toContain('Health check');
});

it('makes confirmed async so await this.$wire.upgrade does not break alpine parsing', function () {
    $upgradeView = file_get_contents(resource_path('views/livewire/upgrade.blade.php'));

    expect($upgradeView)
        ->toContain("Alpine.data('upgradeModal'")
        ->toContain('async confirmed()')
        ->toContain('await this.$wire.upgrade()')
        ->toContain('x-show="!showProgress"')
        ->toContain('registerUpgradeModal');
});

it('shows the upgrade log from the running job', function () {
    InstanceSettings::forceCreate(['id' => 0]);
    $root = Team::factory()->create(['id' => 0]);
    $client = Team::factory()->create();
    $admin = User::factory()->create();
    $admin->teams()->attach($root, ['role' => 'owner']);
    $member = User::factory()->create();
    $member->teams()->attach($client, ['role' => 'member']);

    activity()
        ->withProperties([
            'command' => 'bash /data/coolify/source/upgrade-local.sh',
            'status' => 'in_progress',
        ])
        ->log(json_encode([
            ['order' => 1, 'output' => "Starting local upgrade\n", 'type' => 'out', 'timestamp' => 1, 'batch' => 0],
            ['order' => 2, 'output' => "Building /root/coolify/docker/production/Dockerfile\n", 'type' => 'out', 'timestamp' => 2, 'batch' => 0],
        ], JSON_THROW_ON_ERROR));

    $component = Livewire::actingAs($admin)->test(Upgrade::class);

    expect($component->instance()->upgradeLog()['text'])
        ->toContain('Starting local upgrade')
        ->toContain('Building /root/coolify');

    $status = $component->instance()->getUpgradeStatus();
    expect($status['status'])->toBe('in_progress')
        ->and($status['step'])->toBe(3)
        ->and($status['message'])->toContain('Building /root/coolify');

    expect(Livewire::actingAs($member)->test(Upgrade::class)->instance()->upgradeLog()['text'])->toBe('');

    $script = file_get_contents(base_path('scripts/upgrade-local.sh'));
    expect($script)
        ->toContain("printf '%s\\n' \"\$line\"")
        ->toContain('tee -a "$LOGFILE"')
        ->toContain('Starting local upgrade');
});

it('finishes after the panel container is replaced, even when the status file is gone', function (string $log, string $expected) {
    InstanceSettings::forceCreate(['id' => 0]);
    $root = Team::factory()->create(['id' => 0]);
    $admin = User::factory()->create();
    $admin->teams()->attach($root, ['role' => 'owner']);
    $key = PrivateKey::factory()->create(['team_id' => 0]);
    Server::factory()->create(['id' => 0, 'team_id' => 0, 'private_key_id' => $key->id]);
    // The process that wrote the activity died with the old container.
    activity()
        ->withProperties(['command' => 'bash /data/coolify/source/upgrade-local.sh', 'status' => 'in_progress'])
        ->log(json_encode([
            ['order' => 1, 'output' => "Starting container recreate in the background\n", 'type' => 'out', 'timestamp' => 1, 'batch' => 0],
        ], JSON_THROW_ON_ERROR));
    Process::fake(['*upgrade-status*' => Process::result(''), '*upgrade-2*' => Process::result($log), '*' => Process::result('')]);

    $this->actingAs($admin);
    session(['currentTeam' => $root]);

    InstanceSettings::find(0)->update(['new_version_available' => true]);

    expect((new Upgrade)->getUpgradeStatus()['status'])->toBe($expected);
    expect((bool) InstanceSettings::find(0)->new_version_available)->toBe($expected !== 'complete');
})->with([
    'finished' => ["[x] Waiting for health\n[x] Local upgrade completed", 'complete'],
    'failed' => ['[x] ERROR: The new container did not start.', 'error'],
    'still working' => ['[x] Recreating the coolify service', 'in_progress'],
]);

it('does not take the result of the previous update when a new one starts', function () {
    InstanceSettings::forceCreate(['id' => 0]);
    $root = Team::factory()->create(['id' => 0]);
    $admin = User::factory()->create();
    $admin->teams()->attach($root, ['role' => 'owner']);
    $this->travelTo(now()->subMinutes(5), function () {
        activity()
            ->withProperties(['command' => 'bash /data/coolify/source/upgrade-local.sh', 'status' => 'finished'])
            ->log(json_encode([
                ['order' => 1, 'output' => "Starting container recreate in the background\n", 'type' => 'out', 'timestamp' => 1, 'batch' => 0],
            ], JSON_THROW_ON_ERROR));
    });
    Cache::put('getcloud:upgrade-requested-at', now()->getTimestamp(), 600);

    $this->actingAs($admin);
    session(['currentTeam' => $root]);

    expect((new Upgrade)->getUpgradeStatus())->toMatchArray(['status' => 'in_progress', 'step' => 0]);
});
