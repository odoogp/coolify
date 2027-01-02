<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Where the money came in: a payment gateway, a bank account, cash, or something else.
 */
class GetOdooJournal extends BaseModel
{
    public const TYPES = ['gateway', 'bank', 'transfer', 'cash', 'check', 'other'];

    protected $table = 'get_odoo_journals';

    protected $fillable = [
        'code',
        'name',
        'type',
        'is_active',
        'sequence_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function payments(): HasMany
    {
        return $this->hasMany(GetOdooPayment::class, 'journal_id');
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /** The two gateways record their own payments, so their journals always stay on. */
    public function isGateway(): bool
    {
        return $this->type === 'gateway';
    }

    public function typeLabel(): string
    {
        return self::labelFor($this->type);
    }

    /** What a client may read: the gateway by its name, and only the type of the owner's own accounts. */
    public function publicLabel(): string
    {
        return $this->isGateway() ? $this->name : $this->typeLabel();
    }

    public static function labelFor(string $type): string
    {
        return match ($type) {
            'gateway' => __('Payment gateway'),
            'bank' => __('Bank'),
            'transfer' => __('Wire transfer'),
            'cash' => __('Cash'),
            'check' => __('Check'),
            default => __('Other'),
        };
    }
}
