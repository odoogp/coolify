<?php

namespace App\Support;

use App\Models\LocalFileVolume;
use App\Models\LocalPersistentVolume;
use App\Models\OdooBackup;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledDatabaseBackupExecution;
use App\Models\ScheduledVolumeBackup;
use App\Models\ScheduledVolumeBackupExecution;
use App\Models\Team;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The most recent backup of a team, for the dashboard. An active schedule whose latest run
 * failed comes first, so one good backup never hides another that is failing.
 */
class LastBackup
{
    /**
     * @return array{failed: bool, at: Carbon, project: ?Project}|null
     */
    public static function for(Team $team): ?array
    {
        $runs = self::latestRuns($team, ScheduledDatabaseBackup::class, ScheduledDatabaseBackupExecution::class, 'scheduled_database_backup_id')
            ->concat(self::latestRuns($team, ScheduledVolumeBackup::class, ScheduledVolumeBackupExecution::class, 'scheduled_volume_backup_id'))
            ->concat(self::latestOdooRuns($team))
            ->sortByDesc('at');

        $run = $runs->firstWhere('failed', true) ?? $runs->first();
        if ($run === null) {
            return null;
        }

        return ['failed' => $run['failed'], 'at' => $run['at'], 'project' => $run['project'] ?? self::project($run['schedule'])];
    }

    /**
     * Last finished run of each schedule.
     *
     * @param  class-string<ScheduledDatabaseBackup|ScheduledVolumeBackup>  $scheduleClass
     * @param  class-string<ScheduledDatabaseBackupExecution|ScheduledVolumeBackupExecution>  $executionClass
     */
    private static function latestRuns(Team $team, string $scheduleClass, string $executionClass, string $foreignKey): Collection
    {
        $schedules = $scheduleClass::query()->where('team_id', $team->id)->get()->keyBy('id');
        if ($schedules->isEmpty()) {
            return collect();
        }

        $latestIds = $executionClass::query()
            ->selectRaw('max(id)')
            ->whereIn($foreignKey, $schedules->keys())
            ->whereIn('status', ['success', 'failed'])
            ->groupBy($foreignKey);

        return $executionClass::query()
            ->whereIn('id', $latestIds)
            ->get(['id', $foreignKey, 'status', 'finished_at', 'created_at'])
            ->map(fn ($execution): array => [
                'failed' => $execution->status === 'failed',
                'at' => $execution->finished_at ?? $execution->created_at,
                'schedule' => $schedules->get($execution->{$foreignKey}),
            ])
            // A schedule that was turned off no longer needs fixing.
            ->reject(fn (array $run): bool => $run['failed'] && ! $run['schedule']->enabled)
            ->values()
            ->toBase();
    }

    /**
     * Odoo keeps its own backups per environment, outside the schedules above.
     */
    private static function latestOdooRuns(Team $team): Collection
    {
        $latestIds = OdooBackup::query()
            ->selectRaw('max(id)')
            ->whereHas('environment.project', fn ($query) => $query->where('team_id', $team->id))
            ->whereIn('status', ['complete', 'success', 'partial', 'failed'])
            ->groupBy('environment_id');

        return OdooBackup::query()
            ->with('environment.project')
            ->whereIn('id', $latestIds)
            ->get()
            ->map(fn (OdooBackup $backup): array => [
                'failed' => in_array($backup->status, ['partial', 'failed'], true),
                'at' => $backup->created_at,
                'project' => $backup->environment?->project,
            ])
            ->toBase();
    }

    private static function project(ScheduledDatabaseBackup|ScheduledVolumeBackup $schedule): ?Project
    {
        $resource = $schedule instanceof ScheduledDatabaseBackup ? $schedule->database : $schedule->backupable;
        if ($resource instanceof LocalPersistentVolume || $resource instanceof LocalFileVolume) {
            $resource = $resource->resource;
        }

        $project = data_get($resource, 'service.environment.project') ?? data_get($resource, 'environment.project');

        return $project instanceof Project ? $project : null;
    }
}
