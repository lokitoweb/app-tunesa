<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Activo fijo: nace de la salida de almacén con ese destino (HAL-09), un registro por unidad */
class FixedAsset extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'code', 'name', 'sku', 'brand', 'model', 'serial', 'status', 'product_id', 'stock_movement_id',
        'branch_id', 'department_id', 'employee_id', 'vehicle_id', 'acquired_at', 'cost'];

    protected $casts = ['acquired_at' => 'date', 'cost' => 'decimal:2'];
}
