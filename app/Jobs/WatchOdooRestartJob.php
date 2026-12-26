<?php

namespace App\Jobs;

use App\Models\Service;
use App\Support\GpshNotices;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Waits for Odoo to answer after a docker restart and publishes how it ended.
 */
class WatchOdooRestartJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public int $tries = 1;

    public function __construct(public int $serviceId)
    {
        $this->onQueue('high');
    }

    public function handle(): void
    {
        $service = Service::query()->find($this->serviceId);
        if ($service instanceof Service) {
            GpshNotices::confirmRestart($service);
        }
    }

    public function failed(?Throwable $exception = null): void
    {
        $service = Service::query()->find($this->serviceId);
        if ($service instanceof Service) {
            GpshNotices::restartFailed($service);
        }
    }
}
