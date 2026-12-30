<?php

namespace App\Jobs;

use App\Models\Team;
use App\Support\PlanRenewal;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RemindPlanRenewalsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 3500;

    public function handle(): void
    {
        Team::query()
            ->with('getodooPlan')
            ->where('id', '!=', 0)
            ->whereNotNull('getodoo_plan_id')
            ->whereNotNull('getodoo_plan_paid_until')
            ->chunkById(100, fn ($teams) => $teams->each(fn (Team $team) => PlanRenewal::remind($team)));
    }
}
