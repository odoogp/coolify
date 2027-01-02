<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * HTML the owner wrote for a document. Without a row, the document keeps its original design.
 */
class GetOdooDocumentTemplate extends Model
{
    protected $table = 'get_odoo_document_templates';

    protected $fillable = [
        'key',
        'html',
    ];
}
