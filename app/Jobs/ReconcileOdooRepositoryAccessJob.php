<?php

namespace App\Jobs;

use App\Support\OdooRepositoryAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Takes back repository access from anyone who left a team or no longer deploys code,
 * whichever way they left (user or team deleted, removed, invitation revoked).
 */
class ReconcileOdooRepositoryAccessJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function handle(OdooRepositoryAccess $access): void
    {
        $access->reconcile();
    }
}
