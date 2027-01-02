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
use Throwable;

/**
 * Payments the owner enters by hand: one payment settles one or several invoices of the same client.
 * DomainException messages are written for the screen.
 */
class RegisterGetOdooPayment
{
    public function __construct(
        private SettleGetOdooPlanPayment $plans,
        private SettleGetOdooServerPayment $servers,
        private GetOdooPaymentRecorder $recorder,
    ) {}

    /**
     * @param  Collection<int, GetOdooPlanOrder|GetOdooServerOrder>  $orders
     * @return array{payment: GetOdooPayment, failed: int}
     */
    public function register(
        Collection $orders,
        GetOdooJournal $journal,
        CarbonInterface $paidAt,
        ?string $reference,
        ?string $note,
        bool $renew,
        User $by,
    ): array {
        $this->check($orders, $journal, $renew);

        $payment = null;
        $failed = 0;

        foreach ($orders->sortBy('created_at') as $order) {
            try {
                $from = $this->paidUntil($order);
                $settled = $order instanceof GetOdooPlanOrder
                    ? $this->plans->settleByHand($order, $renew)
                    : $this->servers->settleByHand($order, $renew);

                if (! $settled) {
                    $failed++;

                    continue;
                }

                $to = $this->paidUntil($order->refresh());
                $payment = DB::transaction(function () use ($payment, $order, $journal, $paidAt, $reference, $note, $by, $from, $to): GetOdooPayment {
                    $payment ??= GetOdooPayment::query()->create([
                        'journal_id' => $journal->id,
                        'team_id' => $order->team_id,
                        'client_name' => $order->team?->name,
                        'user_id' => $by->id,
                        'amount' => 0,
                        'paid_at' => $paidAt->toDateString(),
                        'origin' => GetOdooPayment::ORIGIN_MANUAL,
                        'reference' => $reference,
                        'note' => $note,
                    ]);
                    $moved = $from?->toDateString() !== $to?->toDateString();
                    $this->recorder->allocate($payment, $order, $moved ? $from : null, $moved ? $to : null);
                    $payment->update(['amount' => round((float) $payment->amount + (float) $order->amount, 2)]);

                    return $payment;
                });
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        }

        if (! $payment instanceof GetOdooPayment) {
            throw new DomainException(__('The payment could not be applied to the invoice. Nothing was recorded.'));
        }

        return ['payment' => $payment, 'failed' => $failed];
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
                $this->release($allocation);
            }

            $payment->update(['status' => GetOdooPayment::CANCELLED, 'cancelled_at' => now()]);
        });
    }

    private function release(GetOdooPaymentAllocation $allocation): void
    {
        $order = $allocation->invoice;

        if (! $order instanceof GetOdooPlanOrder && ! $order instanceof GetOdooServerOrder) {
            return;
        }

        if ($order instanceof GetOdooServerOrder && $order->purpose !== 'renewal') {
            throw new DomainException(__('This payment already created a server, so it cannot be cancelled.'));
        }

        if ($allocation->period_to !== null) {
            if ($this->paidUntil($order)?->toDateString() !== $allocation->period_to->toDateString()) {
                throw new DomainException(__('The client renewed again after this payment. Cancel the newer payment first.'));
            }

            $from = $allocation->period_from?->toDateString();
            if ($order instanceof GetOdooPlanOrder) {
                Team::query()->whereKey($order->team_id)->update(['getodoo_plan_paid_until' => $from]);
            } else {
                Server::query()->whereKey($order->server_id)->update(['getodoo_paid_until' => $from]);
            }
        }

        $order->update(['status' => 'awaiting_payment']);
    }

    /**
     * @param  Collection<int, GetOdooPlanOrder|GetOdooServerOrder>  $orders
     */
    private function check(Collection $orders, GetOdooJournal $journal, bool $renew): void
    {
        if ($orders->isEmpty()) {
            throw new DomainException(__('Choose at least one pending invoice.'));
        }

        if (! $journal->is_active) {
            throw new DomainException(__('Choose an active journal.'));
        }

        if ($orders->pluck('team_id')->unique()->count() > 1) {
            throw new DomainException(__('One payment can only cover invoices of the same client.'));
        }

        foreach ($orders as $order) {
            if (! $order->acceptsManualPayment()) {
                throw new DomainException(__('One of the invoices is no longer pending. Refresh the page.'));
            }

            if ($renew && $order instanceof GetOdooPlanOrder && (int) $order->team?->getodoo_plan_id !== (int) $order->plan_id) {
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
