<?php

use App\Livewire\Upgrade;
use App\Models\InstanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('has a SemVer version that matches the top of the changelog', function () {
    preg_match_all('/^## (\S+) \(\d{4}-\d{2}-\d{2}\)$/m', file_get_contents(base_path('GETCLOUD_CHANGELOG.md')), $found);
    $versions = $found[1];
    $sorted = $versions;
    usort($sorted, fn (string $a, string $b): int => version_compare($b, $a));

    expect(config('getcloud.version'))->toMatch('/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)\z/')
        ->and($versions[0])->toBe(config('getcloud.version'))
        ->and($versions)->toBe($sorted)
        ->and(array_unique($versions))->toBe($versions);
});

it('is written so the update script can read it', function () {
    $script = file_get_contents(base_path('scripts/upgrade-local.sh'));
    preg_match('/sed -n "([^"]+)"/', substr($script, strpos($script, 'UPSTREAM_VERSION=')), $expression);

    $read = Process::run(['sed', '-n', $expression[1], config_path('getcloud.php')]);

    expect(trim($read->output()))->toBe(config('getcloud.version'));
});

it('shows the versions in the update window', function (array $extra, string $latest) {
    InstanceSettings::forceCreate(['id' => 0]);
    config([
        'getcloud.version' => '1.1.0',
        'app.env' => 'testing',
        'constants.coolify.local_build' => true,
        'constants.coolify.image' => 'coolify-custom:local',
    ]);
    Cache::put('coolify:local-git', ['branch' => 'main', 'head' => str_repeat('a', 40), 'upstream' => str_repeat('b', 40)] + $extra, 60);

    Livewire::test(Upgrade::class)
        ->assertSet('currentVersion', '1.1.0')
        ->assertSet('latestVersion', $latest)
        ->assertSet('isUpgradeAvailable', true);
})->with([
    'a new version' => [['version' => '1.2.0'], '1.2.0'],
    'small changes with the same number' => [['version' => '1.1.0'], '1.1.0 (bbbbbbb)'],
]);
