<?php

namespace App\Jobs;

use App\Models\GpshNotice;
use App\Models\Server;
use App\Support\GpshNotices;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Closes "in progress" notices. A panel update replaces the very container that
 * announced it, so its result can only be read afterwards from the host.
 */
class SettlePendingNoticesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 60;

    public int $tries = 1;

    public function __construct()
    {
        $this->onQueue('high');
    }

    public function handle(): void
    {
        $update = GpshNotice::query()->where('progress', GpshNotices::UPDATING_PANEL)->latest('id')->first();
        $server = $update instanceof GpshNotice ? Server::find(0) : null;
        if ($server instanceof Server) {
            try {
                GpshNotices::settleUpgrade((string) instant_remote_process(
                    [GpshNotices::upgradeOutcomeCommand($update->created_at->getTimestamp())],
                    $server,
                    false,
                    timeout: 20,
                ));
            } catch (Throwable) {
                // The host may be busy replacing containers; the next minute tries again.
            }
        }

        GpshNotices::closeStale();
    }
}
