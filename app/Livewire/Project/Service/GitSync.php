<?php

namespace App\Livewire\Project\Service;

use App\Jobs\SyncServiceGitJob;
use App\Models\GithubApp;
use App\Models\Service;
use App\Models\ServiceGitSync;
use App\Support\GitSync\GitSyncAdapters;
use App\Support\OdooGit;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/**
 * GitHub panel for catalog services. Shows the link (repository, branch, last commit, status)
 * when the service takes code from Git, or why it does not.
 */
class GitSync extends Component
{
    use AuthorizesRequests;

    #[Locked]
    public Service $service;

    public string $repository = '';

    public string $branch = '';

    /** @var array<string, int> full_name => repository id, as GitHub returned them for this installation. */
    #[Locked]
    public array $repositories = [];

    /** @var list<string> */
    #[Locked]
    public array $branches = [];

    public ?string $loadError = null;

    /**
     * @return array<string, string>
     */
    public function getListeners(): array
    {
        $teamId = Auth::user()?->currentTeam()?->id;

        return $teamId === null ? [] : ["echo-private:team.{$teamId},ServiceStatusChanged" => '$refresh'];
    }

    public function mount(Service $service): void
    {
        $this->authorize('view', $service);
        $this->service = $service;
    }

    public function loadRepositories(): void
    {
        $this->authorize('update', $this->service);
        $this->loadError = null;
        $githubApp = $this->githubApp();
        if (! $githubApp instanceof GithubApp) {
            return;
        }

        try {
            $this->repositories = collect(OdooGit::repositories($githubApp))
                ->mapWithKeys(fn (array $repository): array => [$repository['full_name'] => (int) $repository['id']])
                ->sortKeys()
                ->all();
        } catch (Throwable $exception) {
            $this->loadError = $exception->getMessage();
        }
    }

    public function updatedRepository(): void
    {
        $this->authorize('update', $this->service);
        $this->branch = '';
        $this->branches = [];
        $githubApp = $this->githubApp();
        if (! $githubApp instanceof GithubApp || ! array_key_exists($this->repository, $this->repositories)) {
            return;
        }

        try {
            $this->branches = OdooGit::repositoryBranches($githubApp, $this->repository);
            $this->branch = in_array('main', $this->branches, true) ? 'main' : ($this->branches[0] ?? '');
        } catch (Throwable $exception) {
            $this->loadError = $exception->getMessage();
        }
    }

    public function save(): void
    {
        $this->authorize('update', $this->service);
        $githubApp = $this->githubApp();
        if (! $githubApp instanceof GithubApp || GitSyncAdapters::for($this->service) === null) {
            return;
        }
        // Only what GitHub listed for this installation; Locked props cannot be forged from the browser.
        if (! array_key_exists($this->repository, $this->repositories)) {
            $this->addError('repository', __('Choose a repository from the list.'));

            return;
        }
        if (! in_array($this->branch, $this->branches, true)) {
            $this->addError('branch', __('Choose a branch from the list.'));

            return;
        }

        $sync = ServiceGitSync::query()->updateOrCreate(
            ['service_id' => $this->service->id],
            [
                'github_app_id' => $githubApp->id,
                'repository' => $this->repository,
                'repository_id' => $this->repositories[$this->repository],
                'git_branch' => $this->branch,
                'status' => ServiceGitSync::STATUS_UPDATING,
                'last_error' => null,
            ],
        );
        SyncServiceGitJob::dispatch($sync->id);
        $this->dispatch('success', __('GitHub linked. The first sync has started.'));
    }

    public function syncNow(): void
    {
        $this->authorize('update', $this->service);
        $sync = $this->currentSync();
        if (! $sync instanceof ServiceGitSync || $sync->status === ServiceGitSync::STATUS_UPDATING) {
            return;
        }
        $sync->update(['status' => ServiceGitSync::STATUS_UPDATING, 'last_error' => null]);
        SyncServiceGitJob::dispatch($sync->id);
    }

    public function disconnect(): void
    {
        $this->authorize('update', $this->service);
        // Files already copied stay in the service; only the link is removed.
        $this->currentSync()?->delete();
        $this->reset('repository', 'branch', 'repositories', 'branches', 'loadError');
    }

    public function connectGithub(): mixed
    {
        $this->authorize('update', $this->service);
        try {
            $this->service->loadMissing('environment.project');
            $githubApp = OdooGit::beginConnect($this->service->environment->project, 'project.service.configuration', [
                'project_uuid' => $this->service->environment->project->uuid,
                'environment_uuid' => $this->service->environment->uuid,
                'service_uuid' => $this->service->uuid,
            ]);
            if (filled($githubApp->installation_id) && filled($githubApp->private_key_id)) {
                $this->loadRepositories();

                return null;
            }
            if (filled($githubApp->app_id)) {
                return redirect()->away(getInstallationPath($githubApp));
            }

            return redirect()->route('source.github.show', ['github_app_uuid' => $githubApp->uuid]);
        } catch (Throwable $exception) {
            return handleError($exception, $this);
        }
    }

    public function render(): View
    {
        $sync = $this->currentSync();
        $adapter = GitSyncAdapters::for($this->service);

        return view('livewire.project.service.git-sync', [
            'adapter' => $adapter,
            'reasonWithoutGit' => GitSyncAdapters::reasonWithoutGit($this->service),
            'sync' => $sync,
            'githubConnected' => $this->githubApp() instanceof GithubApp,
            'canUpdate' => Auth::user()?->can('update', $this->service) ?? false,
            'commitUrl' => $sync?->last_commit_sha
                ? rtrim((string) ($sync->githubApp?->html_url ?: 'https://github.com'), '/').'/'.$sync->repository.'/commit/'.$sync->last_commit_sha
                : null,
        ]);
    }

    private function currentSync(): ?ServiceGitSync
    {
        return ServiceGitSync::query()->where('service_id', $this->service->id)->first();
    }

    private function githubApp(): ?GithubApp
    {
        $this->service->loadMissing('environment.project');
        $teamId = (int) $this->service->environment?->project?->team_id;

        return OdooGit::installedApp($teamId, Auth::id()) ?? $this->currentSync()?->githubApp;
    }
}
