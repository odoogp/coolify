<?php

namespace App\Livewire\Project\Service;

use App\Models\OdooEnterpriseRelease;
use App\Models\Service;
use App\Support\OdooEnterprise as Enterprise;
use App\Support\OdooGit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use InvalidArgumentException;
use Livewire\Component;

class OdooEnterprise extends Component
{
    use AuthorizesRequests;

    public Service $service;

    public bool $enabled = false;

    public ?int $releaseId = null;

    public function mount(): void
    {
        abort_unless(isInstanceOwner(), 403);
        $current = Enterprise::releaseFor($this->service);
        $this->enabled = $current !== null;
        $this->releaseId = $current?->id ?? $this->releases()->first()?->id;
    }

    public function apply(): void
    {
        abort_unless(isInstanceOwner(), 403);

        try {
            $this->authorize('update', $this->service);
            $release = $this->enabled ? OdooEnterpriseRelease::query()->find($this->releaseId) : null;
            if ($this->enabled && $release === null) {
                $this->dispatch('error', __('Choose an Enterprise release.'));

                return;
            }

            Enterprise::pin($this->service, $release);
            OdooGit::startIfPossible($this->service);
            $this->dispatch('success', $release === null
                ? __('Enterprise is off for this environment. Odoo is restarting.')
                : __('This environment uses Enterprise :release. Odoo is restarting.', ['release' => $release->shortSha()]));
        } catch (InvalidArgumentException $exception) {
            $this->dispatch('error', __($exception->getMessage()));
        } catch (\Throwable $e) {
            handleError($e, $this);
        }
    }

    public function render()
    {
        return view('livewire.project.service.odoo-enterprise', [
            'version' => Enterprise::serviceVersion($this->service),
            'current' => Enterprise::releaseFor($this->service),
            'releases' => $this->releases(),
        ]);
    }

    /**
     * @return Collection<int, OdooEnterpriseRelease>
     */
    private function releases()
    {
        return OdooEnterpriseRelease::query()
            ->where('version', Enterprise::serviceVersion($this->service))
            ->latest('id')
            ->get();
    }
}
