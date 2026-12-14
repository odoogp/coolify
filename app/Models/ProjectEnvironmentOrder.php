<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The order one person chose for the environments of one project.
 */
class ProjectEnvironmentOrder extends Model
{
    protected $fillable = [
        'user_id',
        'project_id',
        'environment_uuids',
    ];

    protected function casts(): array
    {
        return [
            'environment_uuids' => 'array',
        ];
    }
}
