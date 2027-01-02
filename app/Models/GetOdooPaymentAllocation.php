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

    public function invoiceNumber(): string
    {
        $invoice = $this->invoice;

        return $invoice instanceof GetOdooPlanOrder || $invoice instanceof GetOdooServerOrder
            ? $invoice->documentNumber()
            : __('Invoice removed');
    }
}
