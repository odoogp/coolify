<?php

namespace App\Livewire;

use App\Models\Team;
use App\Services\GetOdoo\GetOdooCheckout;
use App\Support\PlanRenewal;
use App\Traits\PaysGetOdooPlan;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class PlanRenewalPrompt extends Component
{
    use PaysGetOdooPlan;

    /** null while asking, then "useful" or "not_yet". */
    public ?string $answer = null;

    public function useful(): void
    {
        $this->answer = 'useful';
    }

    public function notYet(): void
    {
        $team = $this->team();
        if ($team === null || PlanRenewal::question($team) !== PlanRenewal::HALFWAY) {
            return;
        }

        PlanRenewal::close($team, PlanRenewal::HALFWAY);
        PlanRenewal::tellOwner($team);
        refreshSession($team);
        $this->answer = 'not_yet';
    }

    public function close(): void
    {
        $team = $this->team();
        $stage = PlanRenewal::question($team);
        if ($team !== null && $stage !== null) {
            PlanRenewal::close($team, $stage);
            refreshSession($team);
        }
        $this->answer = null;
    }

    public function makeMonthly(GetOdooCheckout $checkout): mixed
    {
        $this->answer = null;

        return $this->enablePlanRecurring($checkout);
    }

    public function render(): View
    {
        $team = $this->team();
        $stage = PlanRenewal::question($team);

        return view('livewire.plan-renewal-prompt', [
            'stage' => $stage,
            'text' => $stage === null ? null : PlanRenewal::text($team, $stage),
            'canBeMonthly' => $stage !== null && PlanRenewal::canBeMonthly(),
            'price' => $stage === null ? null : number_format($team->getodooPlanMonthlyAmount(), 2),
            'helpNumber' => instanceSettings()->whatsappSupportNumber(),
        ]);
    }

    /**
     * Read again from the database: the team in the session keeps old billing data.
     */
    private function team(): ?Team
    {
        $id = currentTeam()?->id;
        if ($id === null || ! $this->canAccessBilling()) {
            return null;
        }

        return Team::query()->with('getodooPlan')->find($id);
    }
}
