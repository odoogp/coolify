<?php

namespace App\Services\GetOdoo;

use App\Models\GetOdooJournal;
use App\Models\GetOdooPayment;
use App\Models\GetOdooPlan;
use App\Models\GetOdooPlanOrder;
use App\Models\GetOdooServerOrder;
use Illuminate\Support\Facades\DB;

/**
 * Writes the payments that arrive by themselves (Wompi and n1co) and links them to their invoice.
 * Safe to call more than once for the same charge.
 */
class GetOdooPaymentRecorder
{
    /** Two monthly charges never come this close: the second notice is about the same charge. */
    private const SAME_CHARGE_DAYS = 20;

    public function recordOnline(GetOdooPlanOrder|GetOdooServerOrder $order, ?string $reference): ?GetOdooPayment
    {
        if ((float) $order->amount <= 0) {
            return null;
        }

        return DB::transaction(function () use ($order, $reference): GetOdooPayment {
            $payment = $this->onlinePayment($order, $this->key($order), $reference);

            if ($payment->wasRecentlyCreated) {
                $this->allocate($payment, $order);
            }

            return $payment;
        });
    }

    /**
     * The client paid online an invoice that was already marked as paid by hand. The money is real,
     * so it is kept as a credit of the client instead of being lost.
     */
    public function recordLate(GetOdooPlanOrder|GetOdooServerOrder $order, ?string $reference): void
    {
        $order->unsetRelation('paymentAllocations');
        $alreadyRecorded = GetOdooPayment::query()->where('external_key', $this->key($order))->exists();

        if ($alreadyRecorded || $order->activePayment() === null) {
            return;
        }

        $this->onlinePayment($order, 'late:'.$this->key($order), $reference);
    }

    /**
     * A subscription charged one more month: it gets its own paid invoice and its payment.
     */
    public function recordSubscriptionCharge(GetOdooPlanOrder|GetOdooServerOrder $source, ?string $reference): void
    {
        if ((float) $source->amount <= 0 || $this->chargedRecently($source)) {
            return;
        }

        DB::transaction(function () use ($source, $reference): void {
            $invoice = $source->replicate([
                'uuid',
                'number',
                'description',
                'n1co_plan_id',
                'n1co_subscription_id',
                'n1co_subscription_status',
                'wompi_link_id',
                'wompi_link_url',
                'wompi_transaction_id',
            ]);
            $invoice->fill([
                'status' => 'paid',
                'purpose' => 'renewal',
                'payment_gateway' => 'n1co',
                'charge_mode' => GetOdooPlan::CHARGE_SUBSCRIPTION,
            ])->save();

            $this->recordOnline($invoice, $reference);
        });
    }

    /** Anything over what the invoice still owes stays as a credit of the client. */
    private function allocate(GetOdooPayment $payment, GetOdooPlanOrder|GetOdooServerOrder $order): void
    {
        $order->unsetRelation('paymentAllocations');
        $amount = min((float) $payment->amount, $order->residual());

        if ($amount > 0) {
            $order->paymentAllocations()->create(['payment_id' => $payment->id, 'amount' => $amount]);
            $order->unsetRelation('paymentAllocations');
        }
    }

    private function onlinePayment(GetOdooPlanOrder|GetOdooServerOrder $order, string $key, ?string $reference): GetOdooPayment
    {
        return GetOdooPayment::query()->firstOrCreate(['external_key' => $key], [
            'journal_id' => $this->journalFor($order)->id,
            'team_id' => $order->team_id,
            'client_name' => $order->team?->name,
            'amount' => $order->amount,
            'paid_at' => now(config('app.timezone'))->toDateString(),
            'origin' => GetOdooPayment::ORIGIN_ONLINE,
            'reference' => $reference !== '' ? $reference : null,
        ]);
    }

    private function journalFor(GetOdooPlanOrder|GetOdooServerOrder $order): GetOdooJournal
    {
        // Orders from before n1co existed have no gateway: they were all Wompi.
        $code = (string) ($order->payment_gateway ?: 'wompi');

        return GetOdooJournal::query()->where('code', $code)->first()
            ?? GetOdooJournal::query()->firstOrCreate(['code' => 'manual'], ['name' => 'Manual', 'type' => 'other']);
    }

    private function key(GetOdooPlanOrder|GetOdooServerOrder $order): string
    {
        return ($order instanceof GetOdooPlanOrder ? 'plan:' : 'server:').$order->id;
    }

    private function chargedRecently(GetOdooPlanOrder|GetOdooServerOrder $source): bool
    {
        return $source->newQuery()
            ->where('team_id', $source->team_id)
            ->where('charge_mode', GetOdooPlan::CHARGE_SUBSCRIPTION)
            ->when($source instanceof GetOdooServerOrder, fn ($query) => $query->where('server_id', $source->server_id))
            ->whereHas('paymentAllocations.payment', fn ($query) => $query
                ->where('status', GetOdooPayment::POSTED)
                ->where('origin', GetOdooPayment::ORIGIN_ONLINE)
                ->where('paid_at', '>', now(config('app.timezone'))->subDays(self::SAME_CHARGE_DAYS)->toDateString()))
            ->exists();
    }
}
