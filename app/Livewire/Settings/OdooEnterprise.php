<?php

namespace App\Livewire\Settings;

use App\Domain\Odoo\OdooVersion;
use App\Models\OdooEnterpriseRelease;
use App\Support\OdooEnterprise as Enterprise;
use App\Support\OdooGit;
use InvalidArgumentException;
use Livewire\Component;
use RuntimeException;

class OdooEnterprise extends Component
{
    public string $repository = '';

    public string $version = '20';

    public function mount(): void
    {
        abort_unless(isInstanceOwner(), 403);
        $this->repository = Enterprise::repository();
    }

    public function save(): void
    {
        abort_unless(isInstanceOwner(), 403);
        $repository = OdooGit::normalizeRepository($this->repository);
        if ($repository !== '' && preg_match('#\A[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\z#', $repository) !== 1) {
            $this->dispatch('error', __('Use the GitHub repository as owner/name.'));

            return;
        }

        instanceSettings()->update(['odoo_enterprise_repository' => $repository === '' ? null : $repository]);
        $this->repository = $repository;
        $this->dispatch('success', __('Enterprise repository saved. No environment changed.'));
    }

    public function sync(): void
    {
        abort_unless(isInstanceOwner(), 403);

        try {
            $release = Enterprise::syncRelease($this->version);
            $this->dispatch('success', $release->wasRecentlyCreated
                ? __('Release :release is available. No environment changed.', ['release' => $release->shortSha()])
                : __('Release :release was already the latest.', ['release' => $release->shortSha()]));
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->dispatch('error', __($exception->getMessage()));
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function render()
    {
        return view('livewire.settings.odoo-enterprise', [
            'versions' => OdooVersion::SUPPORTED,
            'releases' => OdooEnterpriseRelease::query()->withCount('environmentBranches')->latest('id')->limit(20)->get(),
        ]);
    }
}
