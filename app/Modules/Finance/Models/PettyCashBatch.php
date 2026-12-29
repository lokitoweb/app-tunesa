<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Importación de caja chica (informe de pruebas Esolutionsnet, HAL-06): sus movimientos no cuentan en saldos ni
 * reportes hasta que la autorice el responsable de su área en la empresa.
 */
class PettyCashBatch extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['pending' => 'Por autorizar', 'authorized' => 'Autorizada', 'rejected' => 'Rechazada'];

    protected $fillable = ['tenant_id', 'department_id', 'branch_id', 'cash_box', 'file_name', 'status', 'created_by', 'reviewed_by', 'reviewed_at', 'reason'];

    protected $casts = ['reviewed_at' => 'datetime'];

    public function expenses(): HasMany
    {
        return $this->hasMany(PettyCashExpense::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withoutGlobalScopes();
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by')->withoutGlobalScopes();
    }

    /**
     * Responsables de un área en la empresa actual: los de esa área; si no hay, los de todas las áreas; si tampoco,
     * los apoderados que autorizan pagos (Apoderados y firmas). Siempre activos y con el permiso en su rol.
     *
     * @return Collection<int, User>
     */
    public static function approversFor(?int $departmentId): Collection
    {
        $assigned = PettyCashApprover::with('user')->get();
        $able = fn (Collection $rows) => $rows->pluck('user')->filter(fn (?User $u) => $u?->status === 'active' && $u->hasPermission('petty_cash.authorize'))->unique('id')->values();
        foreach ([$departmentId ? $assigned->where('department_id', $departmentId) : collect(), $assigned->whereNull('department_id')] as $rows) {
            if (($people = $able($rows))->isNotEmpty()) {
                return $people;
            }
        }

        return $able(Signatory::with('user')->where('is_active', true)->where('can_authorize', true)->get());
    }

    public function canBeReviewedBy(User $user): bool
    {
        return $this->status === 'pending' && ($user->isSuperAdmin() || static::approversFor($this->department_id)->contains('id', $user->id));
    }

    /** Importaciones que esperan a esta persona (aviso del menú) */
    public static function waitingFor(User $user): int
    {
        if ($user->isSuperAdmin()) {
            return static::where('status', 'pending')->count();
        }

        return static::where('status', 'pending')->selectRaw('department_id, count(*) as n')->groupBy('department_id')->toBase()->get()
            ->sum(fn ($g) => static::approversFor($g->department_id)->contains('id', $user->id) ? (int) $g->n : 0);
    }
}
