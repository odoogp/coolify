<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Money received from a client through one journal. Its allocations say which invoices it paid.
 */
class GetOdooPayment extends BaseModel
{
    public const ORIGIN_ONLINE = 'online';

    public const ORIGIN_MANUAL = 'manual';

    public const POSTED = 'posted';

    public const CANCELLED = 'cancelled';

    protected $table = 'get_odoo_payments';

    protected $fillable = [
        'journal_id',
        'team_id',
        'client_name',
        'user_id',
        'amount',
        'paid_at',
        'origin',
        'status',
        'reference',
        'note',
        'external_key',
        'cancelled_at',
    ];

    protected $attributes = [
        'status' => self::POSTED,
    ];

    protected static function booted(): void
    {
        static::creating(function (GetOdooPayment $payment): void {
            $payment->number ??= GetOdooSequence::take(
                GetOdooJournal::query()->whereKey($payment->journal_id)->value('sequence_id'),
            );
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'paid_at' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    public function journal(): BelongsTo
    {
        return $this->belongsTo(GetOdooJournal::class, 'journal_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(GetOdooPaymentAllocation::class, 'payment_id');
    }

    public function scopePosted(Builder $query): void
    {
        $query->where('status', self::POSTED);
    }

    /**
     * Payments of one client with money that no invoice uses, oldest first.
     *
     * @return Collection<int, self>
     */
    public static function creditsOf(int $teamId): Collection
    {
        return self::query()->with(['journal', 'allocations'])->where('team_id', $teamId)->posted()
            ->orderBy('paid_at')->orderBy('id')->get()
            ->filter(fn (self $payment): bool => $payment->unallocated() > 0)
            ->values();
    }

    public function documentNumber(): string
    {
        return $this->number ?: 'PAG-'.str_pad((string) $this->id, 5, '0', STR_PAD_LEFT);
    }

    public function client(): string
    {
        return trim((string) ($this->team?->name ?: $this->client_name)) ?: __('Client removed');
    }

    public function isCancelled(): bool
    {
        return $this->status === self::CANCELLED;
    }

    public function canBeCancelled(): bool
    {
        return $this->origin === self::ORIGIN_MANUAL && ! $this->isCancelled();
    }

    /** Money received that no invoice uses. */
    public function unallocated(): float
    {
        return $this->isCancelled() ? 0.0 : round((float) $this->amount - (float) $this->allocations->sum('amount'), 2);
    }
}
