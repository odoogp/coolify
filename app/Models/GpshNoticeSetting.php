<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GpshNoticeSetting extends Model
{
    public $incrementing = false;

    protected $table = 'gpsh_notice_settings';

    protected $fillable = [
        'mounted',
        'accessible',
        'expiration',
        'deletion',
        'custom',
        'advice',
        'advice_every_days',
        'keep_days',
        'toast',
        'toast_seconds',
    ];

    protected function casts(): array
    {
        return [
            'mounted' => 'boolean',
            'accessible' => 'boolean',
            'expiration' => 'boolean',
            'deletion' => 'boolean',
            'custom' => 'boolean',
            'advice' => 'boolean',
            'advice_every_days' => 'integer',
            'keep_days' => 'integer',
            'toast' => 'boolean',
            'toast_seconds' => 'integer',
        ];
    }

    /** Container key for the settings row of the current request or job (scoped: flushed between them). */
    private const SCOPED_KEY = 'gpsh.notice-settings.current';

    public static function current(): self
    {
        $app = app();
        if (! $app->bound(self::SCOPED_KEY)) {
            $app->scoped(self::SCOPED_KEY, fn (): self => static::query()->firstOrCreate(['id' => 1]));
        }

        return $app->make(self::SCOPED_KEY);
    }

    protected static function booted(): void
    {
        static::saved(fn () => app()->forgetInstance(self::SCOPED_KEY));
        static::deleted(fn () => app()->forgetInstance(self::SCOPED_KEY));
    }

    public function allows(string $kind): bool
    {
        return in_array($kind, ['mounted', 'accessible', 'expiration', 'deletion', 'custom', 'advice'], true)
            && (bool) $this->getAttribute($kind);
    }
}
