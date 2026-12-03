<?php

namespace App\Traits;

use App\Events\ServiceStatusChanged;
use Throwable;

/**
 * Git syncs flip a status column without touching containers, so nothing else tells the
 * team's open pages to refresh. Broadcasts ServiceStatusChanged when the row is created
 * or its status changes.
 */
trait AnnouncesStatusChanges
{
    abstract protected function statusTeamId(): ?int;

    protected static function bootAnnouncesStatusChanges(): void
    {
        static::created(fn (self $model) => $model->announceStatusChange());
        static::updated(function (self $model): void {
            if ($model->wasChanged('status')) {
                $model->announceStatusChange();
            }
        });
    }

    protected function announceStatusChange(): void
    {
        try {
            $teamId = $this->statusTeamId();
            if ($teamId !== null) {
                ServiceStatusChanged::dispatch($teamId);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
