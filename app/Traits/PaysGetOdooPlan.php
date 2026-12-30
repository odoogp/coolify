<?php

namespace App\Traits;

use App\Models\GetOdooPlan;
use App\Models\GetOdooPlanOrder;
use App\Models\Team;
use App\Services\GetOdoo\GetOdooCheckout;
use App\Support\GetOdooPlanBilling;
use Throwable;

/**
 * Pay the organization plan or make it monthly, from Billing or from the renewal question.
 */
trait PaysGetOdooPlan
{
    public function payPlan(GetOdooCheckout $checkout): mixed
    {
        abort_unless($this->canAccessBilling(), 403);

        $team = currentTeam();
        abort_unless($team instanceof Team && $team->isGetOdooPlanTeam(), 403);

        $plan = $team->getodooPlan;
        abort_unless($plan instanceof GetOdooPlan, 403);

        if ($checkout->provider() === null) {
            return $this->dispatch('error', __('Wompi is not ready for charges.'));
        }

        $amount = $team->getodooPlanMonthlyAmount();
        if ($amount <= 0) {
            return $this->dispatch('error', __('This plan has no monthly price.'));
        }

        $expectedChargeMode = GetOdooPlanBilling::chargeModeForRenewal($team, $plan);
        $pending = GetOdooPlanOrder::query()
            ->where('team_id', $team->id)
            ->where('purpose', 'renewal')
            ->where('status', 'awaiting_payment')
            ->whereNotNull('wompi_link_url')
            ->latest('id')
            ->first();

        if (
            $pending instanceof GetOdooPlanOrder
            && ($pending->payment_gateway ?: 'wompi') === $checkout->provider()
            && $checkout->sameMoney($pending->amount, $amount)
            && ($pending->charge_mode ?: 'once') === $expectedChargeMode
        ) {
            return $this->redirectToPlanPayment($pending, (string) $pending->wompi_link_url, (string) ($pending->charge_mode ?: 'once'));
        }

        if ($pending instanceof GetOdooPlanOrder) {
            GetOdooPlanBilling::invalidatePendingRenewals($team);
        }

        $order = GetOdooPlanOrder::query()->create([
            'team_id' => $team->id,
            'user_id' => auth()->id(),
            'plan_id' => $plan->id,
            'amount' => $amount,
            'status' => 'awaiting_payment',
            'purpose' => 'renewal',
            'payment_gateway' => $checkout->provider(),
            'charge_mode' => $expectedChargeMode,
        ]);

        try {
            $link = $checkout->linkForPlanOrder($order);
        } catch (Throwable $exception) {
            $order->delete();
            report($exception);

            return $this->dispatch('error', __('The payment could not be started.'));
        }

        $chargeMode = $link['charge_mode'] ?? $expectedChargeMode;
        $order->update([
            'wompi_link_id' => $link['id'],
            'wompi_link_url' => $link['url'],
            'n1co_plan_id' => $link['plan_id'] ?? null,
            'charge_mode' => $chargeMode,
        ]);

        return $this->redirectToPlanPayment($order->fresh(), $link['url'], $chargeMode);
    }

    public function enablePlanRecurring(GetOdooCheckout $checkout): mixed
    {
        abort_unless($this->canAccessBilling(), 403);

        $team = currentTeam();
        abort_unless($team instanceof Team && $team->isGetOdooPlanTeam(), 403);

        $paidUntil = $team->getodoo_plan_paid_until?->copy()->startOfDay();
        $stillCovered = $paidUntil !== null && $paidUntil->copy()->endOfDay()->isFuture();

        if ($stillCovered) {
            $team->update([
                'getodoo_plan_billing_preference' => 'recurring',
                'getodoo_plan_recurring_starts_at' => $paidUntil->toDateString(),
            ]);
            GetOdooPlanBilling::invalidatePendingRenewals($team, GetOdooPlan::CHARGE_SUBSCRIPTION);
            $this->refreshBillingTeam($team);
            $this->dispatch('success', __('Recurring billing will start on the next invoice (:date). No charge was made today.', [
                'date' => $paidUntil->isoFormat('D MMM YYYY'),
            ]));

            return null;
        }

        $team->update([
            'getodoo_plan_billing_preference' => 'recurring',
            'getodoo_plan_recurring_starts_at' => now()->startOfDay()->toDateString(),
        ]);
        GetOdooPlanBilling::invalidatePendingRenewals($team);
        $this->refreshBillingTeam($team);

        if ($checkout->provider() === 'n1co') {
            return $this->payPlan($checkout);
        }

        $this->dispatch('success', __('Recurring billing is on. Pay the overdue invoice to finish enrollment.'));

        return null;
    }

    private function refreshBillingTeam(Team $team): void
    {
        refreshSession($team->fresh(['getodooPlan']) ?? $team);
    }

    private function canAccessBilling(): bool
    {
        $user = auth()->user();
        if ($user === null) {
            return false;
        }

        if ($user->canAddServers()) {
            return true;
        }

        $team = currentTeam();

        return $team instanceof Team && $team->isGetOdooPlanTeam() && $user->isAdmin();
    }

    private function redirectToPlanPayment(GetOdooPlanOrder $order, string $paymentUrl, string $chargeMode): mixed
    {
        if ($chargeMode === GetOdooPlan::CHARGE_SUBSCRIPTION && ($order->payment_gateway ?: '') === 'n1co') {
            return redirect()->route('getodoo.plan.order.return', ['order' => $order->uuid]);
        }

        return redirect()->away($paymentUrl);
    }
}
