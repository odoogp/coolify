<?php

namespace App\Models;

use App\Jobs\SyncServiceGitJob;
use App\Support\GitSync\GitCommit;
use App\Traits\AnnouncesStatusChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * GitHub repository + branch a catalog service (WordPress, n8n…) follows.
 */
class ServiceGitSync extends Model
{
    use AnnouncesStatusChanges;

    public const STATUS_IDLE = 'idle';

    public const STATUS_UPDATING = 'updating';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'service_id',
        'github_app_id',
        'repository',
        'repository_id',
        'git_branch',
        'status',
        'last_commit_sha',
        'last_commit_message',
        'last_commit_author',
        'last_synced_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'repository_id' => 'integer',
            'last_synced_at' => 'datetime',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function githubApp(): BelongsTo
    {
        return $this->belongsTo(GithubApp::class);
    }

    public function lastCommit(): ?GitCommit
    {
        return GitCommit::fromArray([
            'sha' => (string) $this->last_commit_sha,
            'message' => (string) $this->last_commit_message,
            'author' => (string) $this->last_commit_author,
        ]);
    }

    /**
     * Queue a sync for every service that follows this repository and branch.
     */
    public static function queueForPush(GithubApp $githubApp, int $repositoryId, string $branch, ?GitCommit $commit = null): int
    {
        $syncs = self::query()
            ->where('repository_id', $repositoryId)
            ->where('git_branch', $branch)
            // The push is signed by this App: follow it when the sync was linked through this App
            // (the shared GetCloud App) or lives in the App's own team.
            ->where(fn ($query) => $query
                ->where('github_app_id', $githubApp->id)
                ->orWhereHas('service.environment.project', fn ($query) => $query->where('team_id', $githubApp->team_id)))
            ->get();

        foreach ($syncs as $sync) {
            $sync->update(['status' => self::STATUS_UPDATING, 'last_error' => null]);
            SyncServiceGitJob::dispatch($sync->id, $commit?->toArray() ?? []);
        }

        return $syncs->count();
    }

    protected function statusTeamId(): ?int
    {
        $teamId = $this->service()->with('environment.project:id,team_id')->first()?->environment?->project?->team_id;

        return $teamId === null ? null : (int) $teamId;
    }
}
