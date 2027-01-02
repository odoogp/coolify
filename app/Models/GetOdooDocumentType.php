<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Which sequence numbers each kind of invoice: plan, server or extra charge.
 */
class GetOdooDocumentType extends Model
{
    public const PLAN = 'plan';

    public const SERVER = 'server';

    public const EXTRA = 'extra';

    protected $table = 'get_odoo_document_types';

    protected $fillable = [
        'code',
        'sequence_id',
    ];

    public function sequence(): BelongsTo
    {
        return $this->belongsTo(GetOdooSequence::class, 'sequence_id');
    }

    public function label(): string
    {
        return match ($this->code) {
            self::PLAN => __('Plan invoices'),
            self::SERVER => __('Server invoices'),
            self::EXTRA => __('Extra charges'),
            default => $this->code,
        };
    }
}
