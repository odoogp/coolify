<?php

namespace App\Livewire\Project;

use App\Domain\Odoo\OdooAbilities;
use App\Jobs\CreateOdooBackupJob;
use App\Jobs\RestoreOdooBackupJob;
use App\Models\Environment;
use App\Models\OdooAuditLog;
use App\Models\OdooBackup;
use App\Models\Project;
use App\Models\User;
use App\Support\EnsureOdooBackupSchedules;
use App\Support\GetOdooBackupFrequency;
use App\Support\GetOdooCountries;
use App\Support\OdooZipBackup;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Livewire\Component;

class OdooBackups extends Component
{
    use AuthorizesRequests;

    public Project $project;

    public Environment $environment;

    public function mount(string $project_uuid, string $environment_uuid): void
    {
        $this->project = Project::query()->where('uuid', $project_uuid)->firstOrFail();
        $this->authorize('view', $this->project);
        $this->environment = $this->project->environments()->where('uuid', $environment_uuid)->firstOrFail();
        abort_unless($this->project->odooProfile !== null, 404);
    }

    public function createBackup(): void
    {
        $this->guard('odoo.backup.create');
        $this->project->loadMissing('team.getodooPlan');
        $plan = $this->project->team?->getodooPlan;
        $user = auth()->user();
        if (! EnsureOdooBackupSchedules::userMayCreateManualBackup($plan, $user)) {
            $this->dispatch('error', __('Contact an advisor to add backups to your plan.'));

            return;
        }

        $bypass = isInstanceOwner() && ! EnsureOdooBackupSchedules::planAllowsBackups($plan);
        $backup = CreateOdooBackupJob::enqueue($this->environment->id, $bypass);
        if ($backup === null) {
            $this->dispatch('error', __('A backup is already in progress.'));

            return;
        }

        $this->dispatch('success', __('Backup queued. Database and filestore are saved together as an Odoo zip.'));
    }

    public function restore(int $backupId): void
    {
        $this->guard('odoo.backup.restore');
        $backup = OdooBackup::query()
            ->whereKey($backupId)
            ->where('environment_id', $this->environment->id)
            ->firstOrFail();

        if (! $backup->hasZip()) {
            $this->dispatch('error', __('Restore requires a complete Odoo backup zip.'));

            return;
        }

        RestoreOdooBackupJob::dispatch($backup->id);
        $this->dispatch('success', __('Restore queued for this branch.'));
    }

    public function deleteBackup(int $backupId): void
    {
        abort_unless(isInstanceOwner(), 403);
        $backup = OdooBackup::query()
            ->whereKey($backupId)
            ->where('environment_id', $this->environment->id)
            ->firstOrFail();

        OdooZipBackup::delete($backup);
        $backup->delete();

        OdooAuditLog::write(auth()->id(), $this->project->id, $this->environment->id, 'odoo.backup.delete', 'finished', [
            'backup_id' => $backupId,
        ]);
        $this->dispatch('success', __('Backup deleted.'));
    }

    public function render()
    {
        $this->project->loadMissing('team.getodooPlan', 'team.getodooPricingArea', 'odooProfile');
        $this->environment->loadMissing('services');
        $plan = $this->project->team?->getodooPlan;
        $planAllows = EnsureOdooBackupSchedules::planAllowsBackups($plan);
        $user = auth()->user();
        $canCreateManual = EnsureOdooBackupSchedules::userMayCreateManualBackup($plan, $user);
        $frequency = (string) ($plan?->backup_frequency ?: GetOdooBackupFrequency::NONE);

        $displayTimezone = $this->displayTimezoneFor($user);
        $backups = OdooBackup::query()
            ->where('environment_id', $this->environment->id)
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(function (OdooBackup $backup) use ($frequency, $displayTimezone): array {
                [$statusLabel, $statusType] = $this->statusPresentation((string) $backup->status);

                return [
                    'id' => $backup->id,
                    'time' => $this->formatBackupTime($backup->created_at, $displayTimezone),
                    'branch' => $this->environment->name,
                    'version' => (string) ($this->project->odooProfile?->odoo_version ?: '-'),
                    'status' => $statusLabel,
                    'statusType' => $statusType,
                    'kind' => match ($backup->kind) {
                        OdooBackup::KIND_AUTOMATIC => __('Automatic :frequency backup', ['frequency' => GetOdooBackupFrequency::label($frequency)]),
                        OdooBackup::KIND_SAFETY => __('Safety copy before a migration or restore'),
                        default => __('Manual backup'),
                    },
                    'automatic' => $backup->kind === OdooBackup::KIND_AUTOMATIC,
                    'complete' => $backup->hasZip(),
                    'busy' => $backup->isBusy(),
                    'downloadUrl' => $backup->hasZip()
                        ? route('download.odoo-backup', ['backupId' => $backup->id])
                        : null,
                ];
            })
            ->all();

        $hasBusy = collect($backups)->contains(fn (array $row): bool => $row['busy']);
        $canDownload = $user !== null && (
            OdooAbilities::allows($user, (int) $this->project->team_id, 'odoo.backup.create')
            || OdooAbilities::allows($user, (int) $this->project->team_id, 'odoo.backup.restore')
        );

        $retention = max(1, (int) ($plan?->backup_retention_days ?: 7));
        $backupScheduleSummary = $planAllows
            ? __('Automatic backups: :frequency · Keep :retention', [
                'frequency' => GetOdooBackupFrequency::label($frequency),
                'retention' => trans_choice(':count day|:count days', $retention, ['count' => $retention]),
            ])
            : __('Automatic backups: :policy', ['policy' => __('Not included')]);

        return view('livewire.project.odoo-backups', [
            'backups' => $backups,
            'hasBusy' => $hasBusy,
            'timeColumnLabel' => $displayTimezone === 'UTC'
                ? __('Time (UTC)')
                : __('Time (:timezone)', ['timezone' => $displayTimezone]),
            'planAllowsAutomatic' => $planAllows,
            'backupFrequency' => $frequency,
            'backupFrequencyLabel' => GetOdooBackupFrequency::label($frequency),
            'backupScheduleSummary' => $backupScheduleSummary,
            'backupsBlockedByPlan' => ! $canCreateManual,
            'canCreate' => $canCreateManual
                && $user !== null
                && OdooAbilities::allows($user, (int) $this->project->team_id, 'odoo.backup.create'),
            'canDownload' => $canDownload,
            'canRestore' => $user !== null && OdooAbilities::allows($user, (int) $this->project->team_id, 'odoo.backup.restore'),
            'canDelete' => isInstanceOwner(),
            'service' => $this->environment->services->first(fn ($row): bool => $row->supportsOdooJupyter()),
        ]);
    }

    private function displayTimezoneFor(?User $user): string
    {
        $iso = strtoupper((string) ($user?->country_iso ?? ''));
        if ($iso === '') {
            $area = $this->project->team?->getodooPricingArea;
            $iso = strtoupper((string) ($area?->iso_code ?: ''));
        }

        return GetOdooCountries::timezone($iso !== '' ? $iso : null);
    }

    private function formatBackupTime(?CarbonInterface $at, string $timezone): string
    {
        if ($at === null) {
            return '-';
        }

        try {
            return $at->copy()->timezone($timezone)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return $at->utc()->format('Y-m-d H:i:s');
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function statusPresentation(string $status): array
    {
        return match ($status) {
            'complete', 'success' => [__('Complete'), 'success'],
            'failed' => [__('Failed'), 'error'],
            'partial' => [__('Partial'), 'warning'],
            'pending', 'running' => [__('In progress'), 'warning'],
            default => [ucfirst($status), 'neutral'],
        };
    }

    private function guard(string $ability): void
    {
        $user = auth()->user();
        if ($user === null || ! OdooAbilities::allows($user, (int) $this->project->team_id, $ability)) {
            abort(403);
        }
    }
}
