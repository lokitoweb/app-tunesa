<?php

namespace App\Modules\Attendance\Models;

use App\Modules\Core\Models\Concerns\BelongsToBranchScope;
use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\Concerns\HasDateOnlyColumns;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Solicitud de horas extra del colaborador (día, de qué hora a qué hora y motivo). La revisa la misma
 * jefatura que aprueba las horas extra de la jornada (OvertimeApproval::query); reglas en OvertimeRequests.
 */
class OvertimeRequest extends Model
{
    use BelongsToTenant, HasDateOnlyColumns, BelongsToBranchScope;

    /** Alcance por sede: [columna de sede, columna de colaborador] (BelongsToBranchScope) */
    public const BRANCH_SCOPE = [null, 'user_id'];

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const CANCELLED = 'cancelled';

    /** Motivo: mínimo de caracteres (informe QA) */
    public const REASON_MIN = 10;

    /** Hasta cuántos días atrás o adelante se puede pedir (mismo margen que las solicitudes de permiso) */
    public const DAYS_BACK = 30;

    public const DAYS_AHEAD = 30;

    protected array $dateOnly = ['work_date'];

    protected $fillable = [
        'tenant_id', 'user_id', 'work_date', 'start_time', 'end_time', 'hours', 'reason',
        'status', 'reviewed_by', 'reviewed_at', 'review_notes',
    ];

    protected $casts = [
        'work_date'   => 'date',
        'hours'       => 'decimal:2',
        'reviewed_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }

    /** Solicitudes vigentes (por revisar o aprobadas) de un colaborador en un día */
    public function scopeActiveOn(Builder $query, int $userId, string $date): Builder
    {
        return $query->where('user_id', $userId)->whereDate('work_date', $date)
            ->whereIn('status', [self::PENDING, self::APPROVED]);
    }

    /** "18:00 – 20:00" */
    public function rangeLabel(): string
    {
        return substr((string) $this->start_time, 0, 5) . ' – ' . substr((string) $this->end_time, 0, 5);
    }
}
