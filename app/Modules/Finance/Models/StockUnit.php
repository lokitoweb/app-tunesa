<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Unidad con número de serie; su SKU, marca, modelo, factura, orden y requerimiento son los de su entrada */
class StockUnit extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'product_id', 'branch_id', 'serial', 'in_movement_id', 'out_movement_id'];

    public function entry(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'in_movement_id');
    }

    public function scopeInStock(Builder $query): Builder
    {
        return $query->whereNull('out_movement_id');
    }
}
