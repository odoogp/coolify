<?php

namespace App\Jobs;

use App\Models\User;
use App\Support\OdooRepositoryAccess;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Gives or takes back one person's push access on the team's Odoo repositories after their
 * membership, role or Odoo permissions change. GitHub calls stay out of the web request.
 */
class SyncOdooRepositoryAccessJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(public int $userId, public int $teamId) {}

    public function uniqueId(): string
    {
        return $this->teamId.':'.$this->userId;
    }

    public function handle(OdooRepositoryAccess $access): void
    {
        $access->sync($this->userId, $this->teamId);
    }

    /**
     * Run once the surrounding transaction commits, so the job sees the new membership.
     */
    public static function forMember(int $userId, int $teamId): void
    {
        self::dispatch($userId, $teamId)->afterCommit();
    }

    /**
     * Re-check every team of the person, e.g. once they record the birth date access waits on.
     */
    public static function forAllTeamsOf(User $user): void
    {
        $user->teams()->pluck('teams.id')->each(fn ($teamId) => self::forMember((int) $user->id, (int) $teamId));
    }
}
