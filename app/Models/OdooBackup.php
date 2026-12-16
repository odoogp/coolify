<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OdooBackup extends Model
{
    public const KIND_MANUAL = 'manual';

    public const KIND_AUTOMATIC = 'automatic';

    /** Taken automatically right before a migration or restore replaces the database. */
    public const KIND_SAFETY = 'safety';

    protected $fillable = [
        'environment_id',
        'database_backup_execution_id',
        'volume_backup_execution_id',
        'status',
        'kind',
        'filename',
        'filesize',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'filesize' => 'integer',
        ];
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    public function databaseExecution(): BelongsTo
    {
        return $this->belongsTo(ScheduledDatabaseBackupExecution::class, 'database_backup_execution_id');
    }

    public function volumeExecution(): BelongsTo
    {
        return $this->belongsTo(ScheduledVolumeBackupExecution::class, 'volume_backup_execution_id');
    }

    public function hasZip(): bool
    {
        return filled($this->filename) && $this->status === 'complete';
    }

    public function isBusy(): bool
    {
        return in_array($this->status, ['pending', 'running'], true);
    }

    public static function environmentIsBusy(int $environmentId): bool
    {
        return self::query()
            ->where('environment_id', $environmentId)
            ->whereIn('status', ['pending', 'running'])
            ->exists();
    }

    public function syncLegs(?int $databaseExecutionId, ?int $volumeExecutionId): void
    {
        $this->database_backup_execution_id = $databaseExecutionId;
        $this->volume_backup_execution_id = $volumeExecutionId;
        $this->status = self::statusFor(
            $databaseExecutionId === null ? null : ScheduledDatabaseBackupExecution::query()->whereKey($databaseExecutionId)->value('status'),
            $volumeExecutionId === null ? null : ScheduledVolumeBackupExecution::query()->whereKey($volumeExecutionId)->value('status'),
        );
        $this->save();
    }

    public static function statusFor(?string $database, ?string $volume): string
    {
        if ($database === null || $volume === null) {
            return 'pending';
        }

        if ($database === 'success' && $volume === 'success') {
            return 'complete';
        }

        if ($database === 'failed' || $volume === 'failed') {
            return $database === 'success' || $volume === 'success' ? 'partial' : 'failed';
        }

        return 'pending';
    }
}
