<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Contact and billing details of a client organization. Only the instance owner sees them.
 */
class GetOdooClientProfile extends Model
{
    public const FIELDS = ['legal_name', 'tax_id', 'contact_name', 'phone', 'email', 'address', 'city', 'country', 'notes'];

    protected $table = 'get_odoo_client_profiles';

    protected $fillable = [
        'team_id',
        'legal_name',
        'tax_id',
        'contact_name',
        'phone',
        'email',
        'address',
        'city',
        'country',
        'notes',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
