<?php

namespace App\Livewire;

use App\Actions\CoolifyTask\RunRemoteProcess;
use App\Actions\Server\UpdateCoolify;
use App\Enums\ProcessStatus;
use App\Models\GpshNotice;
use App\Models\InstanceSettings;
use App\Models\Server;
use App\Services\CoolifyUpgradeStatus;
use App\Support\GpshNotices;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;
use Spatie\Activitylog\Models\Activity;

class Upgrade extends Component
{
    private const REQUESTED_AT = 'getcloud:upgrade-requested-at';

    /** The panel container is replaced in less than this; later, nobody will write the result. */
    private const RECREATE_MINUTES = 10;

    public bool $updateInProgress = false;

    public bool $isUpgradeAvailable = false;

    public string $latestVersion = '';

    public string $currentVersion = '';

    public bool $devMode = false;

    public bool $fullButton = false;

    public bool $showUpdateSteps = false;

    protected $listeners = ['updateAvailable' => 'checkUpdate'];

    public function mount()
    {
        $this->refreshUpgradeState();
    }

    public function checkUpdate()
    {
        try {
            $this->refreshUpgradeState();
        } catch (\Throwable $e) {
            return handleError($e, $this);
        }
    }

    protected function refreshUpgradeState(): void
    {
        $this->currentVersion = config('constants.coolify.version');
        $this->latestVersion = get_latest_version_of_coolify();
        $this->devMode = isDev();

        if ($this->devMode) {
            $this->isUpgradeAvailable = true;

            return;
        }

        if (is_coolify_local_build()) {
            $this->applyLocalUpgradeState();

            return;
        }

        $settings = InstanceSettings::find(0);
        $hasNewerVersion = version_compare($this->latestVersion, $this->currentVersion, '>');
        $newVersionAvailable = (bool) data_get($settings, 'new_version_available', false);

        if ($settings && $newVersionAvailable && ! $hasNewerVersion) {
            $settings->update(['new_version_available' => false]);
            $newVersionAvailable = false;
        }

        $this->isUpgradeAvailable = $hasNewerVersion && $newVersionAvailable;
    }

    protected function applyLocalUpgradeState(): void
    {
        $settings = InstanceSettings::find(0);
        $revision = Cache::get('coolify:local-git');

        if (is_array($revision) && isset($revision['branch'], $revision['head'], $revision['upstream'])) {
            $this->currentVersion = (string) config('getcloud.version');
            $this->latestVersion = (string) ($revision['version'] ?? '');
            if ($this->latestVersion === '' || $this->latestVersion === $this->currentVersion) {
                // Small changes that did not get a new number: the commit tells them apart.
                $this->latestVersion = $this->currentVersion.' ('.substr((string) $revision['upstream'], 0, 7).')';
            }
            $this->isUpgradeAvailable = $revision['head'] !== $revision['upstream'];

            return;
        }

        $this->currentVersion = (string) config('getcloud.version');
        $this->latestVersion = __('New version');
        $this->isUpgradeAvailable = (bool) data_get($settings, 'new_version_available', false);
    }

    public function toggleUpdateSteps(): void
    {
        $this->showUpdateSteps = ! $this->showUpdateSteps;
        $this->skipRender();
    }

    public function upgrade()
    {
        try {
            if (! isInstanceAdmin()) {
                abort(403);
            }
            if ($this->updateInProgress) {
                return;
            }
            $this->updateInProgress = true;
            Cache::put(self::REQUESTED_AT, now()->getTimestamp(), now()->addHours(6));
            $this->announceUpgradeStarted();
            dispatch(function () {
                try {
                    UpdateCoolify::run(manual_update: true);
                } catch (\Throwable $e) {
                    report($e);
                    GpshNotices::rememberUpgradeFailure($e->getMessage());
                }
            })->afterResponse();
        } catch (\Throwable $e) {
            $this->announceUpgradeFailure($e->getMessage());

            return handleError($e, $this);
        }
    }

    private function announceUpgradeStarted(): void
    {
        $notice = GpshNotices::announceUpgradeStarted(
            $this->latestVersion !== '' ? $this->latestVersion : get_latest_version_of_coolify(),
        );
        if (! $notice instanceof GpshNotice) {
            return;
        }

        $this->dispatch('gpsh-toast', title: $notice->title, body: $notice->body, seconds: 8, tone: 'progress');
    }

    public function getUpgradeStatus(): array
    {
        if (! $this->canReadUpgrade()) {
            return ['status' => 'none'];
        }

        $activity = $this->latestUpgradeActivity();
        if ($activity === null && $this->wasJustRequested()) {
            return $this->upgradeVersions() + ['status' => 'in_progress', 'step' => 0, 'message' => 'Preparing update'];
        }

        $processStatus = (string) data_get($activity?->properties, 'status');
        $running = in_array($processStatus, [ProcessStatus::QUEUED->value, ProcessStatus::IN_PROGRESS->value], true);
        // From here the activity stops: the container that writes it is the one being replaced.
        $recreating = str_contains(RunRemoteProcess::decodeOutput($activity), 'Starting container recreate');
        if ($running && ! $recreating) {
            return $this->withFailureNotice($this->statusFromActivity($activity) ?? $this->upgradeVersions() + [
                'status' => 'in_progress',
                'step' => 0,
                'message' => 'Preparing update',
            ]);
        }

        $fromFile = $this->statusFromFile();
        if ($fromFile['status'] !== 'none') {
            return $this->finished($this->withFailureNotice($fromFile));
        }

        if ($recreating) {
            return $this->finished($this->withFailureNotice($this->statusAfterRecreate($activity)));
        }

        $inferred = $this->statusFromActivity($activity);
        if ($inferred !== null) {
            return $this->withFailureNotice($inferred);
        }

        return $this->withFailureNotice($fromFile);
    }

    /**
     * The status file is deleted seconds after the end, so the result is read from the log of the server.
     *
     * @return array<string, mixed>
     */
    private function statusAfterRecreate(Activity $activity): array
    {
        $versions = $this->upgradeVersions();
        $log = $this->upgradeFileLog();

        if (str_contains($log, 'Local upgrade completed')) {
            return $versions + ['status' => 'complete', 'step' => 6, 'message' => 'Upgrade complete'];
        }

        if (preg_match('/\] ERROR: (.+)/', $log, $match) === 1) {
            return $versions + ['status' => 'error', 'step' => 0, 'message' => trim($match[1])];
        }

        if ($activity->updated_at?->lt(now()->subMinutes(self::RECREATE_MINUTES))) {
            return $versions + ['status' => 'error', 'step' => 0, 'message' => __('The server did not confirm the end of the update. Check the log.')];
        }

        return $versions + ['status' => 'in_progress', 'step' => 4, 'message' => 'Starting the new version'];
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function finished(array $status): array
    {
        if ($status['status'] === 'complete') {
            // Otherwise "update available" stays on until the next check.
            Cache::forget('coolify:local-git');
            InstanceSettings::query()->whereKey(0)->where('new_version_available', true)->first()?->update(['new_version_available' => false]);
        }

        return $status;
    }

    private function wasJustRequested(): bool
    {
        $requestedAt = (int) Cache::get(self::REQUESTED_AT, 0);

        return $requestedAt > 0 && now()->getTimestamp() - $requestedAt < 60;
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<string, mixed>
     */
    private function withFailureNotice(array $status): array
    {
        if (($status['status'] ?? '') !== 'error') {
            return $status;
        }

        $notice = GpshNotices::rememberUpgradeFailure((string) ($status['message'] ?? ''));
        if ($notice instanceof GpshNotice) {
            $status['notice'] = [
                'title' => $notice->title,
                'body' => $notice->body,
            ];
        }

        return $status;
    }

    private function announceUpgradeFailure(string $message): void
    {
        $notice = GpshNotices::rememberUpgradeFailure($message);
        if (! $notice instanceof GpshNotice) {
            return;
        }

        $this->dispatch('gpsh-toast', title: $notice->title, body: $notice->body, seconds: 8, tone: 'error');
    }

    /**
     * @return array{text: string}
     */
    public function upgradeLog(): array
    {
        if (! $this->canReadUpgrade()) {
            return ['text' => ''];
        }

        $activity = $this->latestUpgradeActivity();
        $text = RunRemoteProcess::decodeOutput($activity);
        $processStatus = (string) data_get($activity?->properties, 'status');
        $running = in_array($processStatus, [ProcessStatus::QUEUED->value, ProcessStatus::IN_PROGRESS->value], true);
        if (! $running) {
            $file = $this->upgradeFileLog();
            if (strlen($file) > strlen($text)) {
                $text = $file;
            }
        }

        if (strlen($text) > 20000) {
            $text = substr($text, -20000);
        }

        return ['text' => $text];
    }

    private function latestUpgradeActivity(): ?Activity
    {
        // Never the result of an earlier update while the new one starts.
        $requestedAt = (int) Cache::get(self::REQUESTED_AT, 0);
        $since = now()->subHours(6);
        if ($requestedAt > $since->getTimestamp()) {
            $since = now()->setTimestamp($requestedAt)->startOfSecond();
        }

        return Activity::query()
            ->where('created_at', '>=', $since)
            ->where(function ($query) {
                $query->where('properties->command', 'like', '%upgrade-local.sh%')
                    ->orWhere('properties->command', 'like', '%/upgrade.sh%');
            })
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return array{status: string, step?: int, message?: string, running_version: string, target_version: string}|null
     */
    private function statusFromActivity(?Activity $activity): ?array
    {
        $text = RunRemoteProcess::decodeOutput($activity);
        if ($text === '') {
            return null;
        }

        $step = 0;
        if (str_contains($text, 'Local upgrade completed')) {
            $step = 6;
        } elseif (str_contains($text, 'Waiting for health')) {
            $step = 5;
        } elseif (str_contains($text, 'Recreating the coolify') || str_contains($text, 'Starting container recreate')) {
            $step = 4;
        } elseif (str_contains($text, 'Building ')) {
            $step = 3;
        } elseif (str_contains($text, 'Checking out')) {
            $step = 2;
        } elseif (str_contains($text, 'Fetching origin') || str_contains($text, 'Fetching ')) {
            $step = 1;
        }

        $processStatus = (string) data_get($activity?->properties, 'status');
        $status = 'in_progress';
        if ($processStatus === ProcessStatus::ERROR->value || preg_match('/\] ERROR: /', $text) === 1) {
            $status = 'error';
        }

        $lines = preg_split("/\r\n|\n|\r/", trim($text)) ?: [];
        $message = trim((string) end($lines));
        if (strlen($message) > 180) {
            $message = substr($message, -180);
        }

        return $this->upgradeVersions() + [
            'status' => $status,
            'step' => $step,
            'message' => $message !== '' ? $message : 'Update in progress...',
        ];
    }

    /**
     * @return array{status: string, step?: int, message?: string, running_version: string, target_version: string}
     */
    private function statusFromFile(): array
    {
        $versions = $this->upgradeVersions();
        $server = Server::find(0);
        if (! $server) {
            return ['status' => 'none', ...$versions];
        }

        try {
            $content = instant_remote_process(
                ['cat /data/coolify/source/.upgrade-status 2>/dev/null || true'],
                $server,
                false,
                timeout: 8,
            );
            $content = trim($content ?? '');
        } catch (\Throwable) {
            return ['status' => 'none', ...$versions];
        }

        return CoolifyUpgradeStatus::fromFile(
            content: $content,
            runningVersion: $versions['running_version'],
            targetVersion: $versions['target_version'],
        );
    }

    private function upgradeFileLog(): string
    {
        $server = Server::find(0);
        if (! $server) {
            return '';
        }

        try {
            $text = instant_remote_process([
                'bash -c '.escapeshellarg('f=$(ls -1t /data/coolify/source/upgrade-2*.log 2>/dev/null | head -n 1); if [ -n "$f" ]; then tail -n 160 "$f"; fi'),
            ], $server, false, timeout: 8);
        } catch (\Throwable) {
            return '';
        }

        return (string) $text;
    }

    /**
     * @return array{running_version: string, target_version: string}
     */
    private function upgradeVersions(): array
    {
        return [
            'running_version' => $this->currentVersion !== '' ? $this->currentVersion : (string) config('constants.coolify.version'),
            'target_version' => $this->latestVersion !== '' ? $this->latestVersion : get_latest_version_of_coolify(),
        ];
    }

    public function canReadUpgrade(): bool
    {
        return isInstanceAdmin();
    }
}
