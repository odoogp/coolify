<?php

namespace App\Traits;

use App\Models\GetOdooDocumentType;
use App\Models\GetOdooPayment;
use App\Models\GetOdooPaymentAllocation;
use App\Models\GetOdooPlanOrder;
use App\Models\GetOdooSequence;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * An invoice (plan or server order) and the payments that cover it.
 */
trait HasGetOdooPayments
{
    public static function bootHasGetOdooPayments(): void
    {
        static::creating(function (self $invoice): void {
            $invoice->number ??= GetOdooSequence::take(
                GetOdooDocumentType::query()->where('code', $invoice->documentType())->value('sequence_id'),
            );
        });
    }

    public function documentType(): string
    {
        if (! $this instanceof GetOdooPlanOrder) {
            return GetOdooDocumentType::SERVER;
        }

        return $this->purpose === 'extra' ? GetOdooDocumentType::EXTRA : GetOdooDocumentType::PLAN;
    }

    public function documentNumber(): string
    {
        return $this->number
            ?: ($this instanceof GetOdooPlanOrder ? 'P-' : 'S-').str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function paymentAllocations(): MorphMany
    {
        return $this->morphMany(GetOdooPaymentAllocation::class, 'invoice');
    }

    /** The valid payment of this invoice, if any. */
    public function activePayment(): ?GetOdooPayment
    {
        $this->loadMissing('paymentAllocations.payment.journal');

        return $this->paymentAllocations
            ->map(fn (GetOdooPaymentAllocation $allocation): ?GetOdooPayment => $allocation->payment)
            ->first(fn (?GetOdooPayment $payment): bool => $payment instanceof GetOdooPayment && ! $payment->isCancelled());
    }

    /** Statuses a payment entered by hand can settle. */
    public function acceptsManualPayment(): bool
    {
        return in_array($this->status, ['awaiting_payment', 'awaiting_transfer', 'failed'], true) && (float) $this->amount > 0;
    }
}
