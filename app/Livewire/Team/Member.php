<?php

namespace App\Livewire\Team;

use App\Actions\User\RevokeUserTeamTokens;
use App\Domain\Odoo\OdooAbilities;
use App\Enums\Role;
use App\Jobs\SyncOdooRepositoryAccessJob;
use App\Models\User;
use App\Services\AdminCreationQuota;
use App\Support\EnvironmentAccess;
use App\Support\OdooGit;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Member extends Component
{
    use AuthorizesRequests;

    public User $member;

    public mixed $maxProjects = null;

    public mixed $maxEnvironments = null;

    public mixed $maxMembers = null;

    public mixed $maxProductionBranches = null;

    public mixed $maxStagingBranches = null;

    public mixed $maxServices = null;

    public mixed $githubAppId = null;

    public bool $canAddServers = false;

    public bool $canLaunchOnInstanceServer = false;

    /** @var list<string> */
    public array $odooAbilities = [];

    /** Solo ve los ambientes elegidos en $environmentIds. */
    public bool $limitEnvironments = false;

    /** @var list<int|string> */
    public array $environmentIds = [];

    public function mount(): void
    {
        $team = currentTeam();
        if ($team === null) {
            return;
        }

        $pivot = $this->member->teams()->where('teams.id', $team->id)->first()?->pivot;
        $this->maxProjects = $this->quotaInput(data_get($pivot, 'max_projects'));
        $this->maxEnvironments = $this->quotaInput(data_get($pivot, 'max_environments'));
        $this->maxMembers = $this->quotaInput(data_get($pivot, 'max_members'));
        $this->maxProductionBranches = $this->quotaInput(data_get($pivot, 'max_production_branches'));
        $this->maxStagingBranches = $this->quotaInput(data_get($pivot, 'max_staging_branches'));
        $this->maxServices = $this->quotaInput(data_get($pivot, 'max_services'));
        $this->githubAppId = data_get($pivot, 'github_app_id');
        $this->canAddServers = (bool) data_get($pivot, 'can_add_servers');
        $this->canLaunchOnInstanceServer = (bool) data_get($pivot, 'can_launch_on_instance_server');
        $raw = data_get($pivot, 'odoo_abilities');
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        $this->odooAbilities = is_array($decoded) ? OdooAbilities::onlyGrantable(array_map('strval', $decoded)) : [];
        $environmentIds = EnvironmentAccess::decode(data_get($pivot, 'environment_ids'));
        $this->limitEnvironments = $environmentIds !== null;
        $this->environmentIds = $environmentIds ?? [];
    }

    public function saveCreationLimits(): void
    {
        try {
            $team = currentTeam();
            $this->authorize('updateCreationLimits', $team);

            if ($this->getMemberRole() !== Role::ADMIN->value) {
                throw new \Exception('Creation limits apply to admins.');
            }

            $this->maxProjects = $this->blankToNull($this->maxProjects);
            $this->maxEnvironments = $this->blankToNull($this->maxEnvironments);
            $this->maxMembers = $this->blankToNull($this->maxMembers);
            $this->maxProductionBranches = $this->blankToNull($this->maxProductionBranches);
            $this->maxStagingBranches = $this->blankToNull($this->maxStagingBranches);
            $this->maxServices = $this->blankToNull($this->maxServices);
            $this->githubAppId = $this->blankToNull($this->githubAppId);

            $this->validate([
                'maxProjects' => ['nullable', 'integer', 'min:0'],
                'maxEnvironments' => ['nullable', 'integer', 'min:0'],
                'maxMembers' => ['nullable', 'integer', 'min:0'],
                'maxProductionBranches' => ['nullable', 'integer', 'min:0'],
                'maxStagingBranches' => ['nullable', 'integer', 'min:0'],
                'maxServices' => ['nullable', 'integer', 'min:0'],
                'githubAppId' => ['nullable', 'integer'],
            ]);

            $teamId = $team->id;
            if ($this->githubAppId !== null && ! OdooGit::connectedApps($teamId)->contains('id', (int) $this->githubAppId)) {
                throw ValidationException::withMessages([
                    'githubAppId' => __('Select a connected GitHub account.'),
                ]);
            }

            $this->member->teams()->updateExistingPivot($teamId, [
                'max_projects' => $this->maxProjects,
                'max_environments' => $this->maxEnvironments,
                'max_members' => $this->maxMembers,
                'max_production_branches' => $this->maxProductionBranches,
                'max_staging_branches' => $this->maxStagingBranches,
                'max_services' => $this->maxServices,
                'github_app_id' => $this->githubAppId,
                'can_add_servers' => $this->canAddServers,
                'can_launch_on_instance_server' => false,
            ]);
            Cache::forget('user:'.$this->member->id.':team:'.$teamId);
            Cache::forget('team:'.$this->member->id);
            $this->dispatch('success', __('Creation limits saved.'));
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function saveOdooAbilities(): void
    {
        try {
            $team = currentTeam();
            $this->authorize('updateCreationLimits', $team);

            if ($this->getMemberRole() !== Role::MEMBER->value) {
                throw new \Exception('Odoo abilities are granted to members.');
            }

            $this->odooAbilities = OdooAbilities::onlyGrantable($this->odooAbilities);
            $teamId = $team->id;
            $this->member->teams()->updateExistingPivot($teamId, [
                'odoo_abilities' => json_encode($this->odooAbilities),
            ]);
            SyncOdooRepositoryAccessJob::forMember((int) $this->member->id, (int) $teamId);
            $this->dispatch('success', __('Odoo abilities saved.'));
        } catch (\Exception $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function saveEnvironmentAccess(): void
    {
        try {
            $team = currentTeam();
            $this->authorize('limitEnvironments', $team);

            if ($this->getMemberRole() !== Role::MEMBER->value) {
                throw new \Exception(__('Only members can be limited to some environments.'));
            }

            $teamId = (int) $team->id;
            $environmentIds = $this->limitEnvironments
                ? EnvironmentAccess::validated($teamId, $this->environmentIds)
                : null;

            DB::transaction(function () use ($teamId, $environmentIds): void {
                $this->member->teams()->updateExistingPivot($teamId, [
                    'environment_ids' => $environmentIds === null ? null : json_encode($environmentIds),
                ]);
                RevokeUserTeamTokens::forUserTeam($this->member, $teamId);
            });
            $this->environmentIds = $environmentIds ?? [];
            SyncOdooRepositoryAccessJob::forMember((int) $this->member->id, $teamId);
            Cache::forget('user:'.$this->member->id.':team:'.$teamId);
            Cache::forget('team:'.$this->member->id);
            $this->dispatch('success', __('Environment access saved.'));
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function makeAdmin()
    {
        try {
            $this->authorize('manageMembers', currentTeam());

            if (Role::from(auth()->user()->role())->lt(Role::ADMIN)
                || Role::from($this->getMemberRole())->gt(auth()->user()->role())) {
                throw new \Exception('You are not authorized to perform this action.');
            }
            $this->ensureNotLimited();
            $teamId = currentTeam()->id;
            DB::transaction(function () use ($teamId): void {
                $this->member->teams()->updateExistingPivot($teamId, ['role' => Role::ADMIN->value]);
                RevokeUserTeamTokens::forUserTeam($this->member, $teamId);
            });
            SyncOdooRepositoryAccessJob::forMember((int) $this->member->id, (int) $teamId);
            $this->dispatch('reloadWindow');
        } catch (\Exception $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function makeOwner()
    {
        try {
            $this->authorize('manageMembers', currentTeam());

            if (currentTeam()?->isGetOdooPlanTeam()) {
                throw new \Exception(__('This organization keeps one principal: the account that bought the plan. Invitees can be admins, not principals.'));
            }

            if (Role::from(auth()->user()->role())->lt(Role::OWNER)
                || Role::from($this->getMemberRole())->gt(auth()->user()->role())) {
                throw new \Exception('You are not authorized to perform this action.');
            }
            $this->ensureNotLimited();
            $teamId = currentTeam()->id;
            DB::transaction(function () use ($teamId): void {
                $this->member->teams()->updateExistingPivot($teamId, ['role' => Role::OWNER->value]);
                RevokeUserTeamTokens::forUserTeam($this->member, $teamId);
            });
            SyncOdooRepositoryAccessJob::forMember((int) $this->member->id, (int) $teamId);
            $this->dispatch('reloadWindow');
        } catch (\Exception $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function makeReadonly()
    {
        try {
            $this->authorize('manageMembers', currentTeam());

            if (Role::from(auth()->user()->role())->lt(Role::ADMIN)
                || Role::from($this->getMemberRole())->gt(auth()->user()->role())) {
                throw new \Exception('You are not authorized to perform this action.');
            }
            $teamId = currentTeam()->id;
            DB::transaction(function () use ($teamId): void {
                $this->member->teams()->updateExistingPivot($teamId, ['role' => Role::MEMBER->value]);
                RevokeUserTeamTokens::forUserTeam($this->member, $teamId);
            });
            SyncOdooRepositoryAccessJob::forMember((int) $this->member->id, (int) $teamId);
            $this->dispatch('reloadWindow');
        } catch (\Exception $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function remove()
    {
        try {
            $this->authorize('manageMembers', currentTeam());

            if (Role::from(auth()->user()->role())->lt(Role::ADMIN)
                || Role::from($this->getMemberRole())->gt(auth()->user()->role())) {
                throw new \Exception('You are not authorized to perform this action.');
            }
            if (currentTeam()?->isGetOdooPlanTeam() && $this->getMemberRole() === Role::OWNER->value) {
                throw new \Exception(__('Cannot remove the principal from the organization. Delete that account from Users to remove the organization and its projects.'));
            }
            $teamId = currentTeam()->id;
            DB::transaction(function () use ($teamId): void {
                $this->member->teams()->detach($teamId);
                RevokeUserTeamTokens::forUserTeam($this->member, $teamId);
            });
            // Leaving the team takes back the push access GetCloud gave on its repositories.
            SyncOdooRepositoryAccessJob::forMember((int) $this->member->id, (int) $teamId);
            // Clear cache for the removed user - both old and new key formats
            Cache::forget("team:{$this->member->id}");
            Cache::forget("user:{$this->member->id}:team:{$teamId}");
            $this->dispatch('reloadWindow');
        } catch (\Exception $e) {
            $this->dispatch('error', $e->getMessage());
        }
    }

    public function render()
    {
        $team = currentTeam();
        $canEditLimits = $team !== null
            && auth()->user()?->can('updateCreationLimits', $team)
            && $this->getMemberRole() === Role::ADMIN->value;

        $environmentChoices = $this->canLimitEnvironments() ? EnvironmentAccess::options((int) $team->id) : null;
        $pivot = $team === null ? null : $this->member->teams()->where('teams.id', $team->id)->first()?->pivot;

        return view('livewire.team.member', [
            // El modelo pierde el pivot al volver del navegador; el rol se lee siempre de la base.
            'memberRole' => $pivot?->role,
            'limitsSummary' => $this->limitsSummary($pivot),
            'odooSummary' => $this->odooSummary($pivot),
            'environmentSummary' => $this->environmentSummary($pivot, $environmentChoices ?? []),
            'canEditLimits' => $canEditLimits,
            'usage' => $canEditLimits
                ? app(AdminCreationQuota::class)->usage($this->member, $team->id)
                : null,
            'githubApps' => $canEditLimits
                ? OdooGit::connectedApps($team->id)->map(fn ($app): array => ['value' => $app->id, 'label' => $app->name])->all()
                : [],
            'canGrantOdoo' => $team !== null
                && auth()->user()?->can('updateCreationLimits', $team)
                && $this->getMemberRole() === Role::MEMBER->value,
            'grantableOdooAbilities' => OdooAbilities::GRANTABLE,
            'environmentChoices' => $environmentChoices,
        ]);
    }

    /**
     * Los resúmenes salen de lo guardado, no de lo que se está editando.
     */
    private function limitsSummary(mixed $pivot): string
    {
        $limits = collect(['max_projects', 'max_environments', 'max_members', 'max_production_branches', 'max_staging_branches', 'max_services'])
            ->filter(fn (string $column): bool => data_get($pivot, $column) !== null)
            ->count();

        return $limits === 0 ? __('No limit') : trans_choice('{1} :count set|[2,*] :count set', $limits);
    }

    private function odooSummary(mixed $pivot): string
    {
        $raw = data_get($pivot, 'odoo_abilities');
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        $granted = is_array($decoded) ? OdooAbilities::onlyGrantable(array_map('strval', $decoded)) : [];

        return __(':count of :total on', ['count' => count($granted), 'total' => count(OdooAbilities::GRANTABLE)]);
    }

    /**
     * @param  list<array{id: int, label: string}>  $choices
     */
    private function environmentSummary(mixed $pivot, array $choices): string
    {
        $allowed = EnvironmentAccess::decode(data_get($pivot, 'environment_ids'));
        if ($allowed === null) {
            return __('Sees all');
        }

        return __('Sees :count of :total', [
            'count' => count(array_intersect($allowed, array_column($choices, 'id'))),
            'total' => count($choices),
        ]);
    }

    private function canLimitEnvironments(): bool
    {
        $team = currentTeam();

        return $team !== null
            && auth()->user()?->can('limitEnvironments', $team)
            && $this->getMemberRole() === Role::MEMBER->value;
    }

    /**
     * Un administrador maneja todo el equipo, así que primero hay que quitar el límite.
     */
    private function ensureNotLimited(): void
    {
        $pivot = $this->member->teams()->where('teams.id', currentTeam()->id)->first()?->pivot;
        if (EnvironmentAccess::decode($pivot?->environment_ids) !== null) {
            throw new \Exception(__('This person can only see some environments. Give them access to all of them before changing the role.'));
        }
    }

    private function getMemberRole()
    {
        return $this->member->teams()->where('teams.id', currentTeam()->id)->first()?->pivot?->role;
    }

    private function quotaInput(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function blankToNull(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value;
    }
}
