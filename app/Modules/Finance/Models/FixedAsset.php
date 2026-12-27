<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Activo fijo: nace de la salida de almacén con ese destino (HAL-09) o se registra a mano (HAL-11), uno por unidad */
class FixedAsset extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['active' => 'Operativo', 'repair' => 'En reparación', 'damaged' => 'Malogrado', 'retired' => 'De baja'];

    protected $fillable = ['tenant_id', 'code', 'name', 'sku', 'brand', 'model', 'serial', 'status', 'product_id', 'stock_movement_id',
        'branch_id', 'department_id', 'employee_id', 'vehicle_id', 'acquired_at', 'cost', 'notes'];

    protected $casts = ['acquired_at' => 'date', 'cost' => 'decimal:2'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScopes();
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** Responsable (puede ser de otra empresa del grupo con acceso a esta) */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id')->withoutGlobalScopes();
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(AssetTransfer::class)->orderByDesc('id');
    }

    /** El traslado en camino, si lo hay (solo puede haber uno) */
    public function pendingTransfer(): HasOne
    {
        return $this->hasOne(AssetTransfer::class)->where('status', 'pending');
    }
}
