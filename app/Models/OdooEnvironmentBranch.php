<?php

namespace App\Models;

use App\Traits\AnnouncesStatusChanges;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OdooEnvironmentBranch extends Model
{
    use AnnouncesStatusChanges;

    protected $fillable = [
        'environment_id',
        'git_branch',
        'git_repository',
        'repository_id',
        'github_app_id',
        'owner_package_branch',
        'status',
        'domain',
        'subdomain',
        'odoo_version',
        'workers',
        'addons_path',
        'jupyter_enabled',
        'service_id',
        'addons_application_id',
        'last_commit_sha',
        'last_commit_message',
        'last_commit_author',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'workers' => 'integer',
            'jupyter_enabled' => 'boolean',
            'repository_id' => 'integer',
            'github_app_id' => 'integer',
            'last_synced_at' => 'datetime',
        ];
    }

    protected function statusTeamId(): ?int
    {
        $teamId = $this->environment()->with('project:id,team_id')->first()?->project?->team_id;

        return $teamId === null ? null : (int) $teamId;
    }

    /**
     * The GitHub account that reaches this environment's repository; null follows the project's.
     */
    public function githubApp(): BelongsTo
    {
        return $this->belongsTo(GithubApp::class);
    }

    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }
}
