<?php

namespace App\Models;

use App\Support\OdooGit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GpshNotice extends Model
{
    protected $fillable = [
        'title',
        'body',
        'audience',
        'kind',
        'team_id',
        'service_id',
        'created_by',
        'action_url',
        'action_label',
        'progress',
    ];

    public function reads(): HasMany
    {
        return $this->hasMany(GpshNoticeRead::class, 'notice_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function href(): ?string
    {
        if (filled($this->action_url)) {
            return (string) $this->action_url;
        }

        $service = $this->service;
        $environment = $service?->environment;
        $project = $environment?->project;
        if (! $service instanceof Service || $environment === null || $project === null) {
            return null;
        }

        if ($this->kind === 'accessible') {
            // Through the panel, which checks access and makes a login link that lasts a minute.
            if (OdooGit::publicHttpsUrl($service) !== '') {
                return route('project.service.odoo.enter', [
                    'project_uuid' => $project->uuid,
                    'environment_uuid' => $environment->uuid,
                    'service_uuid' => $service->uuid,
                ]);
            }
        }

        return route('project.show', [
            'project_uuid' => $project->uuid,
            'environment' => $environment->uuid,
        ]);
    }

    public function actionLabel(): ?string
    {
        if (filled($this->action_label)) {
            return (string) $this->action_label;
        }

        if ($this->kind === 'accessible' && str_ends_with((string) $this->href(), '/enter')) {
            return __('Open Odoo');
        }

        return filled($this->action_url) ? __('Open') : null;
    }

    /** How the notice looks: success, warning, error, progress or info. */
    public function tone(): string
    {
        if ($this->progress !== null) {
            return 'progress';
        }

        return match ($this->kind) {
            'mounted', 'accessible' => 'success',
            'expiration', 'deletion' => 'warning',
            default => 'info',
        };
    }

    public function audienceLabel(): string
    {
        return $this->audience === 'owner' ? __('For the owner') : __('For clients');
    }

    public function kindLabel(): string
    {
        return match ($this->kind) {
            'mounted' => __('Instance is up'),
            'accessible' => __('Instance is accessible'),
            'expiration' => __('Expirations'),
            'deletion' => __('Instances to delete'),
            'advice' => __('Tips to buy a server'),
            default => __('Custom messages'),
        };
    }
}
