<?php

namespace App\Jobs;

use App\Actions\Service\RestartServiceApplication;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceGitSync;
use App\Notifications\Internal\GeneralNotification;
use App\Support\GitSync\GitCheckout;
use App\Support\GitSync\GitCommit;
use App\Support\GitSync\GithubCommitStatus;
use App\Support\GitSync\GitSyncAdapters;
use App\Support\GitSync\GitSyncRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/**
 * Shared GitHub → service pipeline: checkout, apply through the service's adapter, restart
 * when needed, then record the commit and report the result to GitHub and the team.
 */
class SyncServiceGitJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public int $tries = 1;

    /** @var array<string, string> */
    public array $commit = [];

    /**
     * @param  array<string, string>  $commit  GitCommit::toArray() from the push, empty for a manual sync.
     */
    public function __construct(public int $serviceGitSyncId, array $commit = [])
    {
        $this->commit = $commit;
        $this->onQueue('high');
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('service-git-sync:'.$this->serviceGitSyncId))->releaseAfter(30)->expireAfter(900)];
    }

    public function handle(GitSyncRunner $runner): void
    {
        $sync = ServiceGitSync::query()->with('githubApp', 'service.environment.project.team', 'service.applications')->find($this->serviceGitSyncId);
        if (! $sync instanceof ServiceGitSync) {
            return;
        }
        $service = $sync->service;
        $commit = GitCommit::fromArray($this->commit);
        $targetUrl = $service instanceof Service ? self::serviceUrl($service) : null;

        try {
            $sync->update(['status' => ServiceGitSync::STATUS_UPDATING, 'last_error' => null]);
            GithubCommitStatus::report($sync->githubApp, $sync->repository, $commit, GithubCommitStatus::PENDING, (string) __('Deploying to GetCloud…'), $targetUrl);

            if (! $service instanceof Service) {
                throw new RuntimeException('The service linked to this repository no longer exists.');
            }
            $adapter = GitSyncAdapters::for($service);
            if ($adapter === null) {
                throw new RuntimeException('This service does not take code from GitHub.');
            }
            if ($sync->githubApp === null) {
                throw new RuntimeException('GitHub is no longer connected for this service. Connect it again.');
            }
            $server = $service->server;
            if (! $server instanceof Server) {
                throw new RuntimeException('This service has no server, so the repository cannot be synced.');
            }

            $volume = self::checkoutVolume($service);
            $runner->run(GitCheckout::commands(
                $volume,
                GitCheckout::cloneUrl($sync->githubApp, $sync->repository),
                $sync->git_branch,
                mount: '/repo',
                preserve: [],
                owner: null,
            ), $server);
            $commit = self::headCommit($runner, $server, $volume) ?? $commit;

            $runner->run($adapter->applyCommands($service, $volume), $server);

            foreach ($adapter->applicationsToRestart($service) as $name) {
                $application = $service->applications->firstWhere('name', $name);
                if ($application !== null) {
                    RestartServiceApplication::run($application);
                }
            }

            $sync->update([
                ...($commit?->columns() ?? []),
                'status' => ServiceGitSync::STATUS_IDLE,
                'last_synced_at' => now(),
                'last_error' => null,
            ]);
            GithubCommitStatus::report($sync->githubApp, $sync->repository, $commit, GithubCommitStatus::SUCCESS, (string) __('Live on GetCloud'), $targetUrl);
        } catch (Throwable $exception) {
            $reason = trim($exception->getMessage()) ?: $exception::class;
            $sync->update(['status' => ServiceGitSync::STATUS_FAILED, 'last_error' => mb_substr($reason, 0, 2000)]);
            GithubCommitStatus::report($sync->githubApp, $sync->repository, $commit, GithubCommitStatus::FAILURE, mb_substr($reason, 0, 140), $targetUrl);
            self::notifyFailure($service, $sync, $commit, $reason);
            report($exception);
        }
    }

    /**
     * Separate from the service's own volumes: the checkout is only a staging area.
     */
    public static function checkoutVolume(Service $service): string
    {
        return $service->uuid.'_getcloud-git';
    }

    private static function headCommit(GitSyncRunner $runner, Server $server, string $volume): ?GitCommit
    {
        try {
            return GitCommit::fromLogLine($runner->run([GitCheckout::headCommand($volume, '/repo')], $server));
        } catch (Throwable) {
            return null;
        }
    }

    private static function serviceUrl(Service $service): ?string
    {
        try {
            $service->loadMissing('environment.project');

            return route('project.service.configuration', [
                'project_uuid' => $service->environment->project->uuid,
                'environment_uuid' => $service->environment->uuid,
                'service_uuid' => $service->uuid,
            ]);
        } catch (Throwable) {
            return null;
        }
    }

    private static function notifyFailure(?Service $service, ServiceGitSync $sync, ?GitCommit $commit, string $reason): void
    {
        try {
            $name = $service?->name ?: $sync->repository;
            $at = $commit !== null ? ' @ '.$commit->shortSha() : '';
            $service?->environment?->project?->team?->notify(new GeneralNotification(
                product_name().': '.__('GitHub update failed for :name (:repository:at): :reason', [
                    'name' => $name,
                    'repository' => $sync->repository,
                    'at' => $at,
                    'reason' => mb_substr($reason, 0, 300),
                ])
            ));
        } catch (Throwable) {
        }
    }
}
