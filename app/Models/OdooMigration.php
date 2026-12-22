<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class OdooMigration extends BaseModel
{
    protected $fillable = [
        'project_id',
        'environment_id',
        'team_id',
        'user_id',
        'status',
        'odoo_version',
        'git_repository',
        'database_disk_path',
        'filestore_disk_path',
        'database_original_name',
        'filestore_original_name',
        'addons_disk_path',
        'addons_original_name',
        'error',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** One Odoo backup zip (dump.sql + filestore/ + manifest.json), as Odoo and Odoo.sh download it. */
    public const FORMAT_ODOO_ZIP = 'odoo_zip';

    /**
     * Uploaded migration files live under storage/app/backups, which the production compose mounts from
     * /data/coolify/backups: they survive a Coolify restart or upgrade. Any other storage/app folder does not.
     */
    public const STORAGE_ROOT = 'backups/odoo-migrations';

    /** Restore steps, in order, as the wizard shows them. */
    public const STEPS = ['prepare', 'upload', 'database', 'filestore', 'modules', 'start'];

    public function isOdooZip(): bool
    {
        return data_get($this->meta, 'format') === self::FORMAT_ODOO_ZIP;
    }

    public function hasFiles(): bool
    {
        if ($this->isOdooZip()) {
            return filled($this->database_disk_path);
        }

        return filled($this->database_disk_path) && filled($this->filestore_disk_path);
    }

    /** Folder of this migration's files on the local disk. */
    public function storageDirectory(): string
    {
        return self::STORAGE_ROOT.'/'.$this->project->uuid.'/'.$this->uuid;
    }

    /** The uploaded files are still on disk, not only recorded in the database. */
    public function filesAreOnDisk(): bool
    {
        if (! $this->hasFiles()) {
            return false;
        }

        $disk = Storage::disk('local');
        $paths = array_filter([$this->database_disk_path, $this->isOdooZip() ? null : $this->filestore_disk_path, $this->addons_disk_path]);

        return collect($paths)->every(fn ($path): bool => $disk->exists((string) $path));
    }

    /**
     * @return array<string, array{title: string, description: string}>
     */
    public static function stepTexts(): array
    {
        return [
            'prepare' => ['title' => __('Prepare Odoo'), 'description' => __('Create or start Odoo on the target environment.')],
            'upload' => ['title' => __('Send the backup'), 'description' => __('Copy the zip to the server.')],
            'database' => ['title' => __('Restore the database'), 'description' => __('Replace the database with dump.sql.')],
            'filestore' => ['title' => __('Restore the filestore'), 'description' => __('Copy attachments and images.')],
            'modules' => ['title' => __('Install modules'), 'description' => __('Clone the repository or unpack the modules zip.')],
            'start' => ['title' => __('Start Odoo'), 'description' => __('Restart Odoo with the restored data.')],
        ];
    }

    /**
     * @return list<array{key: string, title: string, description: string, status: string}>
     */
    public function steps(): array
    {
        $saved = (array) data_get($this->meta, 'steps', []);

        $texts = self::stepTexts();
        $texts['modules']['description'] = match (true) {
            $this->hasAddonsZip() => __('Unpack the modules zip into /mnt/extra-addons.'),
            filled($this->git_repository) => __('Clone :repository.', ['repository' => $this->git_repository]),
            default => __('No custom modules for this migration.'),
        };

        return collect($texts)
            ->map(fn (array $text, string $key): array => [
                'key' => $key,
                ...$text,
                'status' => (string) ($saved[$key] ?? 'pending'),
            ])
            ->values()
            ->all();
    }

    public function progressPercent(): int
    {
        if ($this->status === 'complete') {
            return 100;
        }
        $statuses = array_column($this->steps(), 'status');
        $done = count(array_filter($statuses, fn (string $status): bool => in_array($status, ['success', 'skipped'], true)));
        $running = in_array('running', $statuses, true) ? 0.5 : 0;

        return (int) floor((($done + $running) / count(self::STEPS)) * 100);
    }

    /**
     * @return list<string>
     */
    public function logLines(): array
    {
        return array_values((array) data_get($this->meta, 'log', []));
    }

    /** Record a step change and an optional log line; keeps the last 300 lines. */
    public function markStep(string $key, string $status, ?string $line = null): void
    {
        $meta = (array) ($this->meta ?? []);
        $meta['steps'] = [...(array) ($meta['steps'] ?? []), $key => $status];
        if ($line !== null) {
            $meta['log'] = array_slice([...(array) ($meta['log'] ?? []), '['.now()->format('H:i:s').'] '.$line], -300);
        }
        $this->meta = $meta;
        $this->save();
    }

    public function log(string $line): void
    {
        $meta = (array) ($this->meta ?? []);
        $meta['log'] = array_slice([...(array) ($meta['log'] ?? []), '['.now()->format('H:i:s').'] '.$line], -300);
        $this->meta = $meta;
        $this->save();
    }

    public function hasAddonsZip(): bool
    {
        return filled($this->addons_disk_path);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'draft' => __('Draft'),
            'files_ready' => __('Files ready'),
            'queued' => __('Queued'),
            'running' => __('Running'),
            'complete' => __('Complete'),
            'failed' => __('Failed'),
            default => (string) $this->status,
        };
    }
}
