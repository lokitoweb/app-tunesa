<?php

namespace App\Modules\Finance\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Línea de un requerimiento (tdetalle); la empresa la da el requerimiento */
class RequisitionItem extends Model
{
    protected $fillable = ['requisition_id', 'product_id', 'kind', 'detail', 'quantity', 'received_quantity', 'justification', 'unit_price', 'discount_percent', 'subtotal'];

    protected $casts = [
        'quantity' => 'decimal:3', 'received_quantity' => 'decimal:3',
        'unit_price' => 'decimal:4', 'discount_percent' => 'decimal:2', 'subtotal' => 'decimal:2',
    ];

    public function requisition(): BelongsTo
    {
        return $this->belongsTo(Requisition::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Nombre del producto en el catálogo. Cada medida es un producto con su propio stock («LLANTA GOODYEAR» +
     * «ARO 15» = «LLANTA GOODYEAR ARO 15»); un servicio no tiene stock y conserva su nombre genérico.
     */
    public static function catalogName(string $kind, string $name, ?string $detail): string
    {
        [$name, $detail] = [trim($name), trim((string) $detail)];

        return $kind === 'service' || $detail === '' || self::endsWith($name, $detail) ? $name : "{$name} {$detail}";
    }

    /** [nombre genérico, detalle]; si el producto se renombró en el catálogo, manda su nombre */
    public function parts(): array
    {
        $name = (string) $this->product?->name;
        if ($this->kind === 'service' || blank($this->detail)) {
            return [$name, $this->detail];
        }

        return self::endsWith($name, $this->detail) ? [mb_substr($name, 0, -mb_strlen($this->detail) - 1), $this->detail] : [$name, null];
    }

    public function fullName(): string
    {
        return trim(implode(' ', $this->parts()));
    }

    private static function endsWith(string $name, string $detail): bool
    {
        return str_ends_with(mb_strtoupper($name), ' ' . mb_strtoupper($detail));
    }
}
