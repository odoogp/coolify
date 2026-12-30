<?php

namespace App\Jobs;

use App\Models\Service;
use App\Support\DomainBridge;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Keeps the bridge of a service whose address goes through the main server.
 */
class SyncDomainBridgeJob implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public int $serviceId)
    {
        $this->onQueue('high');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('domain-bridge-'.$this->serviceId))->expireAfter(180)->dontRelease()];
    }

    public function handle(): void
    {
        $service = Service::query()->find($this->serviceId);
        if ($service instanceof Service) {
            DomainBridge::sync($service);
        }
    }
}
