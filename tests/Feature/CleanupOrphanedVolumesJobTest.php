<?php

use App\Jobs\CleanupOrphanedVolumesJob;
use App\Models\InstanceSettings;
use App\Models\OdooMigration;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::query()->create(['id' => 0]));
});

it('only treats as orphaned a volume whose GetCloud resource no longer exists', function () {
    $known = ['aaaaaaaaaaaaaaaaaaaaaaaa' => true];
    $recorded = ['postgres-data-bbbbbbbbbbbbbbbbbbbbbbbb' => 1];

    expect(CleanupOrphanedVolumesJob::isOrphan('cccccccccccccccccccccccc_odoo-extra-addons', $known, $recorded))->toBeTrue()
        ->and(CleanupOrphanedVolumesJob::isOrphan('aaaaaaaaaaaaaaaaaaaaaaaa_odoo-extra-addons', $known, $recorded))->toBeFalse()
        ->and(CleanupOrphanedVolumesJob::isOrphan('postgres-data-bbbbbbbbbbbbbbbbbbbbbbbb', $known, $recorded))->toBeFalse()
        ->and(CleanupOrphanedVolumesJob::isOrphan('coolify-db', $known, $recorded))->toBeFalse()
        ->and(CleanupOrphanedVolumesJob::isOrphan('my-manual-volume', $known, $recorded))->toBeFalse()
        ->and(CleanupOrphanedVolumesJob::isOrphan(str_repeat('f', 64), $known, $recorded))->toBeFalse();
});

it('waits seven days after a volume is first seen orphaned before removing it', function () {
    $volume = 'cccccccccccccccccccccccc_odoo-extra-addons';
    $now = 1_800_000_000;

    $first = CleanupOrphanedVolumesJob::orphanVolumes([$volume], [], [], [], $now);
    expect($first['remove'])->toBe([])
        ->and($first['first_seen'])->toBe([$volume => $now]);

    $sixDays = CleanupOrphanedVolumesJob::orphanVolumes([$volume], [], [], $first['first_seen'], $now + 6 * 86400);
    expect($sixDays['remove'])->toBe([]);

    $sevenDays = CleanupOrphanedVolumesJob::orphanVolumes([$volume], [], [], $first['first_seen'], $now + 7 * 86400);
    expect($sevenDays['remove'])->toBe([$volume]);

    $revived = CleanupOrphanedVolumesJob::orphanVolumes([$volume], ['cccccccccccccccccccccccc' => true], [], $first['first_seen'], $now + 8 * 86400);
    expect($revived['remove'])->toBe([])
        ->and($revived['first_seen'])->toBe([]);
});

it('keeps volumes of resources that still exist, even soft-deleted ones', function () {
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $environment = $project->environments()->first() ?? $project->environments()->create(['name' => 'production']);
    $live = Service::factory()->create(['environment_id' => $environment->id]);
    $trashed = Service::factory()->create(['environment_id' => $environment->id]);
    $trashed->delete();

    $known = CleanupOrphanedVolumesJob::knownUuids();

    expect($known)->toHaveKey($live->uuid)
        ->and($known)->toHaveKey($trashed->uuid)
        ->and(CleanupOrphanedVolumesJob::isOrphan($trashed->uuid.'_odoo-extra-addons', $known, []))->toBeFalse();
});

it('deletes temporary files only when older than a day and works with the sudo parser', function () {
    $commands = CleanupOrphanedVolumesJob::temporaryFilesCommands();
    $server = Server::factory()->create(['team_id' => Team::factory()->create()->id]);
    $server->settings->forceFill(['is_build_server' => false])->save();
    $server->user = 'ubuntu';

    $parsed = parseCommandsByLineForSudo(collect($commands), $server);

    expect($commands[0])->toContain("-name 'gpsh-*'")->toContain('-mmin +1440')
        ->and($commands[1])->toContain("-name 'work-*'")->toContain('-mmin +1440')
        ->and($parsed[0])->toStartWith('sudo find /tmp')
        ->and($parsed[1])->toStartWith('sudo find ');
});

it('drops uploaded files of migrations abandoned for a week and keeps recent ones', function () {
    Storage::fake('local');
    $team = Team::factory()->create();
    $project = Project::factory()->create(['team_id' => $team->id]);

    $old = OdooMigration::query()->create(['project_id' => $project->id, 'team_id' => $team->id, 'status' => 'failed']);
    $old->update(['database_disk_path' => $old->storageDirectory().'/backup.zip']);
    Storage::disk('local')->put($old->storageDirectory().'/backup.zip', 'zip');
    OdooMigration::query()->whereKey($old->id)->update(['updated_at' => now()->subDays(8)]);

    $recent = OdooMigration::query()->create(['project_id' => $project->id, 'team_id' => $team->id, 'status' => 'files_ready']);
    $recent->update(['database_disk_path' => $recent->storageDirectory().'/backup.zip']);
    Storage::disk('local')->put($recent->storageDirectory().'/backup.zip', 'zip');

    (new CleanupOrphanedVolumesJob)->handle();

    expect(Storage::disk('local')->exists($old->storageDirectory().'/backup.zip'))->toBeFalse()
        ->and($old->fresh()->database_disk_path)->toBeNull()
        ->and(Storage::disk('local')->exists($recent->storageDirectory().'/backup.zip'))->toBeTrue()
        ->and($recent->fresh()->database_disk_path)->not->toBeNull();
});
