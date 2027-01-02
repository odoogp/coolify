<?php

namespace App\Models;

use App\Traits\HasGetOdooPayments;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GetOdooServerOrder extends BaseModel
{
    use HasGetOdooPayments;

    protected $table = 'get_odoo_server_orders';

    protected $fillable = [
        'team_id',
        'user_id',
        'offer_id',
        'private_key_id',
        'server_id',
        'server_name',
        'description',
        'location',
        'amount',
        'status',
        'purpose',
        'payment_gateway',
        'charge_mode',
        'n1co_plan_id',
        'n1co_subscription_id',
        'n1co_subscription_status',
        'wompi_link_id',
        'wompi_link_url',
        'wompi_transaction_id',
    ];

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(GetOdooServerOffer::class, 'offer_id');
    }

    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    public function privateKey(): BelongsTo
    {
        return $this->belongsTo(PrivateKey::class);
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'awaiting_payment' => __('Pending payment'),
            'awaiting_transfer' => __('Waiting for the transfer'),
            'provisioning' => __('Payment in progress'),
            'provisioned', 'paid' => __('Paid'),
            'failed' => __('Failed'),
            'cancelled' => __('Cancelled'),
            default => (string) $this->status,
        };
    }

    public function statusType(): string
    {
        return match ($this->status) {
            'provisioned', 'paid' => 'success',
            'failed' => 'error',
            'awaiting_payment' => 'warning',
            default => 'neutral',
        };
    }
}
