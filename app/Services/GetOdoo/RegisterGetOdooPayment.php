<?php

namespace App\Services\GetOdoo;

use App\Models\GetOdooJournal;
use App\Models\GetOdooPayment;
use App\Models\GetOdooPaymentAllocation;
use App\Models\GetOdooPlanOrder;
use App\Models\GetOdooServerOrder;
use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Payments the owner enters by hand, and which invoices each payment covers. An invoice is settled when its
 * payments reach the total; money left over stays as a credit of the client.
 * DomainException messages are written for the screen.
 */
class RegisterGetOdooPayment
{
    public function __construct(
        private SettleGetOdooPlanPayment $plans,
        private SettleGetOdooServerPayment $servers,
    ) {}

    /**
     * Without invoices the whole payment is a credit of the client.
     *
     * @param  Collection<int, GetOdooPlanOrder|GetOdooServerOrder>  $orders
     * @return array{payment: GetOdooPayment, failed: int}
     */
    public function register(
        Collection $orders,
        ?Team $client,
        GetOdooJournal $journal,
        float $amount,
        CarbonInterface $paidAt,
        ?string $reference,
        ?string $note,
        bool $renew,
        User $by,
    ): array {
        if (! $journal->is_active) {
            throw new DomainException(__('Choose an active journal.'));
        }

        if ($orders->isEmpty() && ! $client instanceof Team) {
            throw new DomainException(__('Choose the client of this payment.'));
        }

        $this->check($orders, $renew);

        $payment = GetOdooPayment::query()->create([
            'journal_id' => $journal->id,
            'team_id' => $client?->id,
            'client_name' => $client?->name,
            'user_id' => $by->id,
            'amount' => round($amount, 2),
            'paid_at' => $paidAt->toDateString(),
            'origin' => GetOdooPayment::ORIGIN_MANUAL,
            'reference' => $reference,
            'note' => $note,
        ]);

        $failed = $this->applyAll($payment, $orders, $renew, $by);

        if ($orders->isNotEmpty() && ! $payment->allocations()->exists()) {
            $payment->delete();

            throw new DomainException(__('The payment could not be applied to the invoice. Nothing was recorded.'));
        }

        return ['payment' => $payment->refresh(), 'failed' => $failed];
    }

    /**
     * Uses the credit of a payment in pending invoices of the same client, oldest first.
     *
     * @param  Collection<int, GetOdooPlanOrder|GetOdooServerOrder>  $orders
     * @return int invoices that could not be settled
     */
    public function apply(GetOdooPayment $payment, Collection $orders, bool $renew, User $by): int
    {
        if ($payment->fresh()?->unallocated() <= 0) {
            throw new DomainException(__('This payment has no money left to use.'));
        }

        if ($orders->contains(fn ($order): bool => $order->team_id === null || (int) $order->team_id !== (int) $payment->team_id)) {
            throw new DomainException(__('One payment can only cover invoices of the same client.'));
        }

        $this->check($orders, $renew);

        return $this->applyAll($payment, $orders, $renew, $by);
    }

    /**
     * Separates a payment from one invoice: the money goes back to credit and the invoice is pending again.
     */
    public function unapply(GetOdooPaymentAllocation $allocation): void
    {
        DB::transaction(function () use ($allocation): void {
            $payment = GetOdooPayment::query()->whereKey($allocation->payment_id)->lockForUpdate()->firstOrFail();
            $allocation = $payment->allocations()->with('invoice')->whereKey($allocation->id)->firstOrFail();

            if ($payment->isCancelled()) {
                throw new DomainException(__('This payment is cancelled.'));
            }

            $this->release($allocation->setRelation('payment', $payment));
            $allocation->delete();
        });
    }

    /**
     * Undoes a payment entered by mistake: its invoices are pending again and the dates it moved go back.
     */
    public function cancel(GetOdooPayment $payment): void
    {
        DB::transaction(function () use ($payment): void {
            $payment = GetOdooPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $payment->canBeCancelled()) {
                throw new DomainException(__('Only payments entered by hand can be cancelled.'));
            }

            // Newest first: several invoices of the same client moved the same date one after another.
            foreach ($payment->allocations()->with('invoice')->orderByDesc('id')->get() as $allocation) {
                $this->release($allocation->setRelation('payment', $payment));
            }

            $payment->update(['status' => GetOdooPayment::CANCELLED, 'cancelled_at' => now()]);
        });
    }

    /**
     * @param  Collection<int, GetOdooPlanOrder|GetOdooServerOrder>  $orders
     */
    private function applyAll(GetOdooPayment $payment, Collection $orders, bool $renew, User $by): int
    {
        $failed = 0;

        foreach ($orders->sortBy('created_at') as $order) {
            if ($payment->fresh()->unallocated() <= 0) {
                break;
            }

            try {
                // Extra charges are not a month of the plan, unless the owner asks for it on that one invoice.
                $this->applyTo($payment, $order, $renew && ($orders->count() === 1 || $order->purpose !== 'extra'), $by);
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        return $failed;
    }

    /**
     * The money is set apart first, so two screens cannot spend the same credit; then the invoice is settled.
     */
    private function applyTo(GetOdooPayment $payment, GetOdooPlanOrder|GetOdooServerOrder $order, bool $renew, User $by): void
    {
        [$allocation, $amount] = DB::transaction(function () use ($payment, $order, $by): array {
            $payment = GetOdooPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $fresh = $order->newQuery()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $amount = min($payment->unallocated(), $fresh->residual());

            if ($payment->isCancelled() || ! $fresh->acceptsManualPayment() || $amount <= 0) {
                throw new RuntimeException('The invoice or the payment changed before it was applied.');
            }

            $allocation = $fresh->paymentAllocations()->firstOrNew(['payment_id' => $payment->id], ['amount' => 0]);
            $allocation->fill(['amount' => round((float) $allocation->amount + $amount, 2), 'user_id' => $by->id])->save();

            return [$allocation, $amount];
        });

        $order->refresh()->unsetRelation('paymentAllocations');

        if ($order->residual() > 0) {
            return;
        }

        try {
            $from = $this->paidUntil($order);
            $settled = $order instanceof GetOdooPlanOrder
                ? $this->plans->settleByHand($order, $renew)
                : $this->servers->settleByHand($order, $renew);

            if (! $settled) {
                throw new RuntimeException('The invoice could not be settled.');
            }
        } catch (Throwable $exception) {
            $left = round((float) $allocation->amount - $amount, 2);
            $left > 0 ? $allocation->update(['amount' => $left]) : $allocation->delete();

            throw $exception;
        }

        $to = $this->paidUntil($order->refresh());

        if ($from?->toDateString() !== $to?->toDateString()) {
            $allocation->update(['period_from' => $from?->toDateString(), 'period_to' => $to?->toDateString()]);
        }
    }

    private function release(GetOdooPaymentAllocation $allocation): void
    {
        $order = $allocation->invoice;
        $settled = $order instanceof GetOdooPlanOrder || $order instanceof GetOdooServerOrder
            ? in_array($order->status, ['paid', 'provisioned', 'provisioning'], true)
            : false;

        // An invoice still pending, cancelled or removed only loses the money that was set apart.
        if (! $settled) {
            return;
        }

        if ($order instanceof GetOdooServerOrder && $order->purpose !== 'renewal') {
            throw new DomainException(__('This payment already created a server, so it cannot be cancelled.'));
        }

        $active = $order->paymentAllocations()->with('payment')->get()
            ->reject(fn (GetOdooPaymentAllocation $item): bool => $item->payment->isCancelled());

        if ($active->contains(fn (GetOdooPaymentAllocation $item): bool => $item->isAutomatic())) {
            throw new DomainException(__('This invoice was settled by an online payment, so it cannot go back to pending.'));
        }

        // With several payments, only the one that completed the invoice moved the date.
        $moved = $active->first(fn (GetOdooPaymentAllocation $item): bool => $item->period_to !== null);

        if ($moved instanceof GetOdooPaymentAllocation) {
            if ($this->paidUntil($order)?->toDateString() !== $moved->period_to->toDateString()) {
                throw new DomainException(__('The client renewed again after this payment. Cancel the newer payment first.'));
            }

            $from = $moved->period_from?->toDateString();
            if ($order instanceof GetOdooPlanOrder) {
                Team::query()->whereKey($order->team_id)->update(['getodoo_plan_paid_until' => $from]);
            } else {
                Server::query()->whereKey($order->server_id)->update(['getodoo_paid_until' => $from]);
            }
            $moved->update(['period_from' => null, 'period_to' => null]);
        }

        $order->update(['status' => 'awaiting_payment']);
    }

    /**
     * @param  Collection<int, GetOdooPlanOrder|GetOdooServerOrder>  $orders
     */
    private function check(Collection $orders, bool $renew): void
    {
        if ($orders->pluck('team_id')->unique()->count() > 1) {
            throw new DomainException(__('One payment can only cover invoices of the same client.'));
        }

        foreach ($orders as $order) {
            if (! $order->acceptsManualPayment()) {
                throw new DomainException(__('One of the invoices is no longer pending. Refresh the page.'));
            }

            if ($renew && $order->purpose !== 'extra' && $order instanceof GetOdooPlanOrder && (int) $order->team?->getodoo_plan_id !== (int) $order->plan_id) {
                throw new DomainException(__('The client no longer has the plan of this invoice. Turn off the renewal to record the payment.'));
            }
        }
    }

    private function paidUntil(GetOdooPlanOrder|GetOdooServerOrder $order): ?CarbonInterface
    {
        $date = $order instanceof GetOdooPlanOrder
            ? Team::query()->whereKey($order->team_id)->value('getodoo_plan_paid_until')
            : Server::query()->whereKey($order->server_id)->value('getodoo_paid_until');

        return $date === null ? null : Carbon::parse($date);
    }
}
