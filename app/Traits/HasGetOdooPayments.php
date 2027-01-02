<?php

namespace App\Traits;

use App\Models\GetOdooDocumentType;
use App\Models\GetOdooPayment;
use App\Models\GetOdooPaymentAllocation;
use App\Models\GetOdooPlanOrder;
use App\Models\GetOdooSequence;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Collection;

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

    /**
     * Payments applied to this invoice, without the cancelled ones.
     *
     * @return Collection<int, GetOdooPaymentAllocation>
     */
    public function activeAllocations(): Collection
    {
        $this->loadMissing('paymentAllocations.payment.journal');

        return $this->paymentAllocations
            ->filter(fn (GetOdooPaymentAllocation $allocation): bool => $allocation->payment instanceof GetOdooPayment && ! $allocation->payment->isCancelled())
            ->values();
    }

    /** What the payments have not covered yet. */
    public function residual(): float
    {
        return max(0.0, round((float) $this->amount - (float) $this->activeAllocations()->sum('amount'), 2));
    }

    /** The valid payment of this invoice, if any. */
    public function activePayment(): ?GetOdooPayment
    {
        return $this->activeAllocations()->first()?->payment;
    }

    /**
     * How a paid invoice was paid, for the client: never the payment number, reference, notes or journal name.
     */
    public function paidWith(): ?string
    {
        if (! in_array($this->status, ['paid', 'provisioned'], true) || (float) $this->amount <= 0) {
            return null;
        }

        $methods = $this->activeAllocations()
            ->map(fn (GetOdooPaymentAllocation $allocation): string => $allocation->payment->journal->publicLabel())
            ->unique();

        return $methods->join(', ') ?: null;
    }

    /** Statuses a payment entered by hand can settle. */
    public function acceptsManualPayment(): bool
    {
        return in_array($this->status, ['awaiting_payment', 'awaiting_transfer', 'failed'], true) && (float) $this->amount > 0;
    }
}
