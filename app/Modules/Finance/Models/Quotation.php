<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Cotización de un proveedor para un requerimiento */
class Quotation extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id', 'requisition_id', 'supplier_id', 'number', 'bank', 'account_number', 'approved_by', 'stage',
        'quoted_at', 'expires_at', 'contact', 'phone', 'amount', 'currency', 'notes', 'is_selected', 'file_path',
        'item_prices', 'prices_include_igv', 'exchange_rate',
    ];

    protected $casts = ['quoted_at' => 'datetime', 'expires_at' => 'datetime', 'amount' => 'decimal:2', 'is_selected' => 'boolean',
        'item_prices' => 'array', 'prices_include_igv' => 'boolean', 'exchange_rate' => 'decimal:4'];

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(Requisition::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
