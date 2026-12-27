<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Traslado de un activo entre sedes (HAL-11): el activo cambia de sede recién cuando el destino confirma que lo recibió */
class AssetTransfer extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['pending' => 'En camino', 'received' => 'Recibido', 'cancelled' => 'Anulado'];

    protected $fillable = ['tenant_id', 'fixed_asset_id', 'from_branch_id', 'to_branch_id', 'sent_at', 'employee_id', 'sent_by', 'status', 'closed_by', 'closed_at', 'notes', 'closing_notes'];

    protected $casts = ['sent_at' => 'date', 'closed_at' => 'datetime'];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(FixedAsset::class, 'fixed_asset_id');
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id')->withoutGlobalScopes();
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id')->withoutGlobalScopes();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id')->withoutGlobalScopes();
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by')->withoutGlobalScopes();
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by')->withoutGlobalScopes();
    }

    /**
     * Confirma el destino: su nuevo responsable, quien supervisa esa sede o quien administra los activos. Quien lo
     * envió no confirma su propio envío, salvo que sea también quien queda a cargo.
     */
    public function canBeReceivedBy(User $user): bool
    {
        return $this->status === 'pending' && ($this->employee_id === $user->id
            || ($this->sent_by !== $user->id && ($user->hasPermission('assets.manage') || Branch::whereKey($this->to_branch_id)->supervisedBy($user)->exists())));
    }

    /** Traslados que esperan a esta persona (aviso del menú) */
    public static function waitingFor(User $user): int
    {
        return static::where('status', 'pending')->get()->filter(fn (self $t) => $t->canBeReceivedBy($user))->count();
    }
}
