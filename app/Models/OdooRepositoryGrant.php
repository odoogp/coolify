<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Push access GetCloud gave one team member on one Odoo repository.
 */
class OdooRepositoryGrant extends Model
{
    protected $fillable = [
        'team_id',
        'user_id',
        'github_app_id',
        'repository',
        'github_login',
    ];

    public function githubApp(): BelongsTo
    {
        return $this->belongsTo(GithubApp::class);
    }
}
