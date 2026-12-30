<?php

namespace App\Jobs;

use App\Models\GpshNoticeSetting;
use App\Models\Team;
use App\Support\ServerAdvice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SuggestServersJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $uniqueFor = 3500;

    public function handle(): void
    {
        if (! GpshNoticeSetting::current()->allows('advice')) {
            return;
        }

        Team::query()
            ->with(['servers', 'getodooPlan'])
            ->where('id', '!=', 0)
            ->whereNotNull('getodoo_plan_id')
            ->chunkById(100, fn ($teams) => $teams->each(fn (Team $team) => ServerAdvice::announce($team)));
    }
}
