<?php

namespace App\Support;

use App\Actions\CoolifyTask\RunRemoteProcess;
use App\Enums\ProcessStatus;
use App\Models\GpshNotice;
use App\Models\GpshNoticeSetting;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use App\Models\User;
use App\Services\CoolifyUpgradeStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\Models\Activity;

class GpshNotices
{
    /** Values of the "progress" column: what a notice is still waiting for. */
    public const RESTARTING = 'odoo_restart';

    public const UPDATING_PANEL = 'panel_update';

    /** Longer than the slowest watcher, so only an orphan notice gets here. */
    private const STALE_AFTER_MINUTES = 60;

    private const UPGRADE_COMPLETED_MARKER = 'GPSH_UPGRADE_COMPLETED';

    /**
     * @return list<string>
     */
    public static function kinds(): array
    {
        return ['mounted', 'accessible', 'expiration', 'deletion', 'custom', 'advice'];
    }

    public static function publish(
        ?Service $service,
        string $kind,
        string $title,
        string $body,
        string $audience = 'clients',
        ?int $teamId = null,
        ?int $userId = null,
        ?string $actionUrl = null,
        ?string $actionLabel = null,
        ?string $progress = null,
    ): ?GpshNotice {
        if (! GpshNoticeSetting::current()->allows($kind)) {
            return null;
        }
        if (! in_array($audience, ['owner', 'clients'], true)) {
            $audience = 'clients';
        }

        return GpshNotice::query()->create([
            'title' => $title,
            'body' => $body,
            'audience' => $audience,
            'kind' => $kind,
            'team_id' => $audience === 'clients' ? $teamId : null,
            'service_id' => $service?->id,
            'created_by' => $userId,
            'action_url' => $actionUrl,
            'action_label' => $actionLabel,
            'progress' => $progress,
        ]);
    }

    /**
     * Invoice reminders for GetOdoo servers (due soon / overdue). Uses kind "expiration".
     *
     * @param  'due_soon'|'overdue'  $state
     */
    public static function announceServerInvoice(Server $server, string $state): ?GpshNotice
    {
        if (! in_array($state, ['due_soon', 'overdue'], true)) {
            return null;
        }

        if ($server->getodoo_offer_id === null || (int) $server->id === 0 || $server->team_id === null) {
            return null;
        }

        $paidUntil = $server->getodoo_paid_until;
        if ($paidUntil === null) {
            return null;
        }

        $dayKey = $paidUntil->toDateString();
        $cacheKey = 'gpsh:server-invoice:'.$server->id.':'.$state.':'.$dayKey;
        if (! Cache::add($cacheKey, true, now()->addDays(2))) {
            return null;
        }

        $name = $server->name;
        $date = $paidUntil->isoFormat('D MMM YYYY');

        if ($state === 'overdue') {
            $title = __('Invoice overdue');
            $body = __('The invoice for :name was due on :date. Open Billing to pay or manage the plan.', [
                'name' => $name,
                'date' => $date,
            ]);
        } else {
            $title = __('Invoice due soon');
            $body = __('The invoice for :name is due on :date. Open Billing to review your invoices.', [
                'name' => $name,
                'date' => $date,
            ]);
        }

        return self::publish(
            null,
            'expiration',
            $title,
            $body,
            'clients',
            (int) $server->team_id,
            null,
            route('server.billing'),
            __('View my invoices'),
        );
    }

    /**
     * Bell + toast for instance owners when a Coolify/getodoo update actually starts.
     * Deduped so manual click + UpdateCoolify::update() only create one notice.
     */
    public static function announceUpgradeStarted(?string $targetVersion = null): ?GpshNotice
    {
        if (! GpshNoticeSetting::current()->allows('custom')) {
            return null;
        }

        if (! Cache::add('gpsh:upgrade-started', true, now()->addHours(2))) {
            return null;
        }

        $targetVersion = is_string($targetVersion) ? trim($targetVersion) : '';
        $body = $targetVersion !== ''
            ? __('An update to :version is in progress. Please wait until it finishes.', ['version' => $targetVersion])
            : __('An update is in progress. Please wait until it finishes.');

        return self::publish(
            null,
            'custom',
            __('Update in progress'),
            $body,
            'owner',
            null,
            Auth::id(),
            progress: self::UPDATING_PANEL,
        );
    }

    /**
     * Read on the host how the update started at $since went. The script removes its
     * status file ten seconds after finishing, so the log is what proves it completed.
     */
    public static function upgradeOutcomeCommand(int $since): string
    {
        $script = <<<'BASH'
cd /data/coolify/source
if [ -f .upgrade-status ]; then cat .upgrade-status; fi
for log in $(find . -maxdepth 1 -name "upgrade-2*.log" -newermt "@__SINCE__"); do
  if grep -qE "Local upgrade completed|Coolify upgrade completed successfully" "$log"; then
    echo
    echo __MARKER__
  fi
done
BASH;

        return 'bash -c '.escapeshellarg(str_replace(
            ['__SINCE__', '__MARKER__'],
            [(string) $since, self::UPGRADE_COMPLETED_MARKER],
            $script,
        ));
    }

    public static function settleUpgrade(string $output): void
    {
        $pending = GpshNotice::query()->where('progress', self::UPDATING_PANEL)->latest('id')->first();
        if (! $pending instanceof GpshNotice) {
            return;
        }

        $outcome = CoolifyUpgradeStatus::outcome(strtok($output, "\n") ?: '', $pending->created_at);
        if (($outcome['status'] ?? null) === 'error') {
            self::rememberUpgradeFailure($outcome['message']);

            return;
        }
        if ($outcome === null && ! str_contains($output, self::UPGRADE_COMPLETED_MARKER)) {
            return;
        }

        self::closeUpgrade();
        self::publish(
            null,
            'custom',
            __('Update completed'),
            __(':product was updated and is running.', ['product' => product_name()]),
            'owner',
        );
    }

    /**
     * @return bool whether an update was being announced
     */
    private static function closeUpgrade(): bool
    {
        Cache::forget('gpsh:upgrade-started');

        return GpshNotice::query()->where('progress', self::UPDATING_PANEL)->delete() > 0;
    }

    public static function rememberUpgradeFailure(string $message): ?GpshNotice
    {
        if (! GpshNoticeSetting::current()->allows('custom')) {
            return null;
        }

        $message = trim($message);
        if ($message === '') {
            $message = __('The update stopped before it finished.');
        }

        // A new attempt always gets its result, even if it fails the same way as the last one.
        $wasPending = self::closeUpgrade();
        if (! Cache::add('gpsh:upgrade-failure:'.sha1($message), true, now()->addHours(6)) && ! $wasPending) {
            return null;
        }

        return self::publish(
            null,
            'custom',
            __('Update did not finish'),
            $message,
            'owner',
            null,
            Auth::id(),
        );
    }

    public static function announce(Service $service, string $kind, ?string $body = null): ?GpshNotice
    {
        $service->loadMissing('environment.project', 'environment.odooBranch');
        $name = self::serviceLabel($service);
        $title = $kind === 'mounted' ? __('Odoo is up') : __('Odoo is accessible');
        $body ??= $kind === 'mounted'
            ? __('The containers for :name are running.', ['name' => $name])
            : __('You can open :name.', ['name' => $name]);

        // Clear a stale addons-sync "failed" once Odoo is actually reachable.
        if (in_array($kind, ['mounted', 'accessible'], true)) {
            $branch = $service->environment?->odooBranch;
            if ($branch !== null && $branch->status === 'failed') {
                $branch->update(['status' => 'idle']);
            }
        }
        if ($kind === 'accessible') {
            self::closeRestart($service);
        }

        return self::publish(
            $service,
            $kind,
            $title,
            $body,
            'clients',
            $service->environment?->project?->team_id,
        );
    }

    /**
     * Bell + toast signal when a client (or admin) clicks Restart on an Odoo service.
     */
    public static function announceRestarting(Service $service): ?GpshNotice
    {
        $service->loadMissing('environment.project');
        $name = self::serviceLabel($service);

        return self::publish(
            $service,
            'custom',
            __('Odoo is restarting'),
            __('The instance :name started restarting.', ['name' => $name]),
            'clients',
            $service->environment?->project?->team_id,
            Auth::id(),
            progress: self::RESTARTING,
        );
    }

    /**
     * Ask Odoo itself whether it came back and publish the answer.
     */
    public static function confirmRestart(Service $service, int $attempts = 40): ?GpshNotice
    {
        $service->loadMissing('environment.project');
        $name = self::serviceLabel($service);
        $answer = OdooGit::answers($service, $attempts);

        if ($answer === 'ready') {
            return self::announce($service, 'accessible', __(':name finished restarting and is answering.', ['name' => $name]));
        }

        return self::restartFailed($service, $answer === 'error'
            ? __(':name restarted but answers with an error. It is usually a module in the last change. Check the logs.', ['name' => $name])
            : null);
    }

    public static function restartFailed(Service $service, ?string $body = null): ?GpshNotice
    {
        self::closeRestart($service);

        return self::publishServiceProblem(
            $service,
            __('Odoo did not come back'),
            $body ?? __(':name is not answering after the restart. Check the logs.', ['name' => self::serviceLabel($service)]),
            'project.service.logs',
            __('See logs'),
        );
    }

    /**
     * A push or manual module update that never reached the instance.
     */
    public static function updateFailed(Service $service): ?GpshNotice
    {
        return self::publishServiceProblem(
            $service,
            __('Update did not finish'),
            __('The last change was not applied to :name. Open Deployments to see why.', ['name' => self::serviceLabel($service)]),
            'project.service.deployments',
            __('See deployments'),
        );
    }

    private static function publishServiceProblem(Service $service, string $title, string $body, string $route, string $actionLabel): ?GpshNotice
    {
        $environment = $service->environment;
        $project = $environment?->project;

        return self::publish(
            $service,
            'custom',
            $title,
            $body,
            'clients',
            $project?->team_id,
            null,
            $project === null ? null : route($route, [
                'project_uuid' => $project->uuid,
                'environment_uuid' => $environment->uuid,
                'service_uuid' => $service->uuid,
            ]),
            $actionLabel,
        );
    }

    private static function closeRestart(Service $service): void
    {
        GpshNotice::query()->where('progress', self::RESTARTING)->where('service_id', $service->id)->delete();
    }

    /**
     * Last resort when whoever had to report the result died: stop saying "in progress".
     */
    public static function closeStale(): void
    {
        GpshNotice::query()
            ->whereNotNull('progress')
            ->where('created_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->each(function (GpshNotice $notice): void {
                $isRestart = $notice->progress === self::RESTARTING;
                $notice->update([
                    'progress' => null,
                    'title' => $isRestart ? __('Restart not confirmed') : __('Update not confirmed'),
                    'body' => $isRestart
                        ? __('We could not confirm that Odoo came back. Open it to check.')
                        : __('We could not confirm how the update ended. Check the version in Platform settings.'),
                ]);
                if (! $isRestart) {
                    Cache::forget('gpsh:upgrade-started');
                }
            });
    }

    public static function hasPending(): bool
    {
        return GpshNotice::query()->whereNotNull('progress')->exists();
    }

    public static function watch(Service $service, string $output, string $status, bool &$mounted, bool &$accessible): void
    {
        if (! $mounted && str_contains($output, 'The service containers are running.')) {
            $mounted = true;
            self::announce($service, 'mounted');
        }
        if (! $accessible && $status === ProcessStatus::FINISHED->value) {
            $accessible = true;
            self::announce($service, 'accessible');
        }
    }

    /**
     * Poll a StartService / restart activity until it finishes (or fails), publishing notices.
     */
    public static function watchActivity(Service $service, Activity $activity, int $timeoutSeconds = 1200): void
    {
        $mounted = false;
        $accessible = false;
        $deadline = time() + max(60, $timeoutSeconds);
        while (time() < $deadline) {
            $status = RunRemoteProcess::readStatus($activity);
            $output = RunRemoteProcess::logContains($activity, 'The service containers are running.')
                ? 'The service containers are running.'
                : '';
            self::watch($service, $output, $status, $mounted, $accessible);
            if ($status === ProcessStatus::FINISHED->value) {
                return;
            }
            if (in_array($status, [
                ProcessStatus::ERROR->value,
                ProcessStatus::KILLED->value,
                ProcessStatus::CANCELLED->value,
            ], true)) {
                break;
            }
            sleep(3);
        }

        // The start script also fails for reasons that leave Odoo running (a certificate
        // that is still pending, for example), so Odoo has the last word.
        self::confirmRestart($service, 3);
    }

    private static function serviceLabel(Service $service): string
    {
        $service->loadMissing('environment.project');

        return trim((string) $service->environment?->project?->name.' / '.(string) $service->environment?->name, ' /');
    }

    /**
     * Same rule as User::canAddServers(), for a team that may not be the open one.
     */
    private static function canBuyServers(Team $team): bool
    {
        $role = $team->pivot->role ?? null;

        return ($role === 'owner' && User::clientsCanConnectServers())
            || (in_array($role, ['owner', 'admin'], true) && (bool) $team->pivot->can_add_servers);
    }

    public static function forgetExpired(): void
    {
        $days = (int) GpshNoticeSetting::current()->keep_days;
        if ($days < 1) {
            return;
        }

        GpshNotice::query()->where('created_at', '<', now()->subDays($days))->delete();
    }

    public static function forUser(User $user): Builder
    {
        self::forgetExpired();
        $enabled = array_values(array_filter(
            self::kinds(),
            fn (string $kind): bool => GpshNoticeSetting::current()->allows($kind),
        ));
        $query = GpshNotice::query()->whereIn('kind', $enabled === [] ? ['__none__'] : $enabled)->orderByDesc('id');
        if ($user->isInstanceOwner()) {
            // Tips are for the clients; the owner does not need a copy of each one.
            return $query->where('kind', '!=', 'advice');
        }

        $teams = $user->teams()->get();
        $teamIds = $teams->pluck('id');
        $buyerTeamIds = $teams->filter(fn (Team $team): bool => self::canBuyServers($team))->pluck('id');

        return $query->where('audience', 'clients')->where(function (Builder $query) use ($teamIds): void {
            $query->whereNull('team_id')->orWhereIn('team_id', $teamIds);
        })->where(function (Builder $query) use ($buyerTeamIds): void {
            $query->where('kind', '!=', 'advice')->orWhereIn('team_id', $buyerTeamIds);
        })->when(EnvironmentAccess::restrictions($user), fn (Builder $query, array $restrictions) => $query
            ->where(fn (Builder $query) => $query
                ->whereNull('team_id')
                ->orWhereNotIn('team_id', array_keys($restrictions))
                ->orWhereHas('service')));
    }
}
