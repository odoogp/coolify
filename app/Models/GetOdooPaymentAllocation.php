<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * How much of one payment went to one invoice (a plan order or a server order).
 */
class GetOdooPaymentAllocation extends Model
{
    protected $table = 'get_odoo_payment_allocations';

    protected $fillable = [
        'payment_id',
        'invoice_type',
        'invoice_id',
        'amount',
        'period_from',
        'period_to',
        'user_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'period_from' => 'date',
            'period_to' => 'date',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(GetOdooPayment::class, 'payment_id');
    }

    public function invoice(): MorphTo
    {
        return $this->morphTo();
    }

    /** Applied by the gateway notice, not by the owner. */
    public function isAutomatic(): bool
    {
        return $this->user_id === null && $this->payment->origin === GetOdooPayment::ORIGIN_ONLINE;
    }

    /** Key of the page of the invoice, or null when it was removed. */
    public function invoiceKey(): ?string
    {
        return match (true) {
            $this->invoice instanceof GetOdooPlanOrder => 'plan-'.$this->invoice->id,
            $this->invoice instanceof GetOdooServerOrder => 'server-'.$this->invoice->id,
            default => null,
        };
    }

    public function invoiceNumber(): string
    {
        $invoice = $this->invoice;

        return $invoice instanceof GetOdooPlanOrder || $invoice instanceof GetOdooServerOrder
            ? $invoice->documentNumber()
            : __('Invoice removed');
    }
}
