<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Factura de compra con la que entró mercadería al almacén (HAL-09) */
class StockInvoice extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'supplier_id', 'requisition_id', 'branch_id', 'series', 'number', 'issued_at', 'currency', 'exchange_rate', 'total', 'user_id'];

    protected $casts = ['issued_at' => 'date', 'exchange_rate' => 'decimal:4', 'total' => 'decimal:2'];

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class)->withTrashed();
    }

    public function document(): string
    {
        return "{$this->series}-{$this->number}";
    }

    /** «f001 - 00077» y «F001-77» son la misma factura */
    public static function normalize(string $document): string
    {
        [$series, $number] = array_pad(explode('-', preg_replace('/[^A-Z0-9-]/', '', mb_strtoupper($document)), 2), 2, '');

        return $series . '-' . ltrim($number, '0');
    }
}
