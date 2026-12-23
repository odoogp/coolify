<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OdooEnterpriseRelease extends Model
{
    protected $fillable = [
        'repository',
        'version',
        'commit_sha',
        'commit_message',
        'committed_at',
    ];

    protected function casts(): array
    {
        return [
            'committed_at' => 'datetime',
        ];
    }

    public function environmentBranches(): HasMany
    {
        return $this->hasMany(OdooEnvironmentBranch::class);
    }

    public function shortSha(): string
    {
        return substr($this->commit_sha, 0, 8);
    }

    public function label(): string
    {
        return trim($this->shortSha().' · '.($this->committed_at?->format('Y-m-d') ?? '').' · '.$this->commit_message, ' ·');
    }
}
