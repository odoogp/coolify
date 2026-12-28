<?php

namespace App\Support;

use App\Domain\Odoo\OdooAbilities;
use App\Models\GithubApp;
use App\Models\OdooEnvironmentBranch;
use App\Models\OdooProfile;
use App\Models\OdooRepositoryGrant;
use App\Models\User;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Who on a team may push to its Odoo repositories. Only people who deploy code get push:
 * team owners and admins, and members granted staging or production deploys. Everyone else
 * (view-only clients, backup-only consultants) gets nothing, and access GetCloud gave is
 * taken back when the person leaves the team or loses the right.
 */
class OdooRepositoryAccess
{
    /**
     * Bring one person's GitHub access on the team's Odoo repositories in line with their role.
     */
    public function sync(int $userId, int $teamId): void
    {
        $user = User::query()->find($userId);
        $repositories = $this->repositories($teamId);

        if (! $user instanceof User || ! $this->canPush($user, $teamId)) {
            $this->revokeAll($userId, $teamId);

            return;
        }

        foreach ($repositories as $repository => $app) {
            $grant = OdooRepositoryGrant::query()
                ->where('team_id', $teamId)
                ->where('user_id', $userId)
                ->where('repository', $repository)
                ->first();
            $login = $grant?->github_login ?? $this->knownLogin($userId, $teamId) ?? $this->loginForEmail($app, (string) $user->email);
            if ($login === null || ! $this->addCollaborator($app, $repository, $login)) {
                continue;
            }
            OdooRepositoryGrant::query()->updateOrCreate(
                ['team_id' => $teamId, 'user_id' => $userId, 'repository' => $repository],
                ['github_app_id' => $app->id, 'github_login' => $login],
            );
        }

        // A repository the team no longer uses: drop the access it gave.
        OdooRepositoryGrant::query()
            ->where('team_id', $teamId)
            ->where('user_id', $userId)
            ->whereNotIn('repository', array_keys($repositories->all()))
            ->get()
            ->each(fn (OdooRepositoryGrant $grant) => $this->revoke($grant));
    }

    /**
     * Revoke every grant whose person left the team or no longer deploys code. Catches all the
     * ways someone leaves a team (user or team deleted, invitation revoked) without hooking each.
     */
    public function reconcile(): int
    {
        $revoked = 0;
        OdooRepositoryGrant::query()
            ->select(['team_id', 'user_id'])
            ->distinct()
            ->get()
            ->each(function (OdooRepositoryGrant $pair) use (&$revoked): void {
                $user = User::query()->find($pair->user_id);
                if ($user instanceof User && $this->canPush($user, (int) $pair->team_id)) {
                    return;
                }
                $revoked += $this->revokeAll((int) $pair->user_id, (int) $pair->team_id);
            });

        return $revoked;
    }

    public function canPush(User $user, int $teamId): bool
    {
        // No proven adult age, no code access (invited people who have not opened the link yet).
        if ($user->needsBirthDate()) {
            return false;
        }
        // Membership first: the instance owner is not a collaborator on every client repository.
        $role = $user->teams()->where('team_id', $teamId)->first()?->pivot?->role;
        if ($role === null) {
            return false;
        }
        // Un repositorio guarda el código de varios ambientes: con un límite de ambientes no se da acceso.
        if (EnvironmentAccess::isRestricted($user, $teamId)) {
            return false;
        }
        if (in_array($role, ['owner', 'admin'], true)) {
            return true;
        }

        $grants = OdooAbilities::grants((int) $user->id, $teamId);

        return in_array('odoo.staging.deploy', $grants, true) || in_array('odoo.production.deploy', $grants, true);
    }

    /**
     * Every Odoo repository of the team (project repositories and environments' own ones),
     * keyed by owner/name, with the GitHub App that reaches it.
     *
     * @return Collection<string, GithubApp>
     */
    public function repositories(int $teamId): Collection
    {
        $repositories = collect();
        $profiles = OdooProfile::query()
            ->whereHas('project', fn ($query) => $query->where('team_id', $teamId))
            ->with(['githubApp', 'project.environments.odooBranch.githubApp'])
            ->get();

        foreach ($profiles as $profile) {
            $candidates = [[(string) $profile->git_repository, $profile->githubApp]];
            foreach ($profile->project?->environments ?? [] as $environment) {
                $branch = $environment->odooBranch;
                if ($branch instanceof OdooEnvironmentBranch) {
                    $candidates[] = [(string) $branch->git_repository, $branch->githubApp ?? $profile->githubApp];
                }
            }
            foreach ($candidates as [$name, $app]) {
                if ($app instanceof GithubApp && preg_match('#\A[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\z#', $name) === 1 && ! $repositories->has($name)) {
                    $repositories->put($name, $app);
                }
            }
        }

        return $repositories;
    }

    private function revokeAll(int $userId, int $teamId): int
    {
        $grants = OdooRepositoryGrant::query()->where('team_id', $teamId)->where('user_id', $userId)->with('githubApp')->get();
        $grants->each(fn (OdooRepositoryGrant $grant) => $this->revoke($grant));

        return $grants->count();
    }

    private function revoke(OdooRepositoryGrant $grant): void
    {
        $app = $grant->githubApp;
        // Keep the record when GitHub refuses, so the next reconcile tries again.
        if ($app instanceof GithubApp && ! $this->removeCollaborator($app, $grant->repository, $grant->github_login)) {
            return;
        }
        $grant->delete();
    }

    private function knownLogin(int $userId, int $teamId): ?string
    {
        $login = OdooRepositoryGrant::query()->where('team_id', $teamId)->where('user_id', $userId)->value('github_login');

        return is_string($login) && $login !== '' ? $login : null;
    }

    protected function loginForEmail(GithubApp $app, string $email): ?string
    {
        try {
            return OdooGit::githubLoginForEmail($app, $email);
        } catch (Throwable) {
            return null;
        }
    }

    protected function addCollaborator(GithubApp $app, string $repository, string $login): bool
    {
        try {
            $response = githubApi($app, '/repos/'.$repository.'/collaborators/'.rawurlencode($login), 'put', ['permission' => 'push'], false);

            return (int) data_get($response, 'status', 0) < 300;
        } catch (Throwable) {
            return false;
        }
    }

    protected function removeCollaborator(GithubApp $app, string $repository, string $login): bool
    {
        try {
            $response = githubApi($app, '/repos/'.$repository.'/collaborators/'.rawurlencode($login), 'delete', null, false);
            $status = (int) data_get($response, 'status', 0);

            // 404: already gone (left GitHub, repository deleted) counts as revoked.
            return $status < 300 || $status === 404;
        } catch (Throwable) {
            return false;
        }
    }
}
