<?php

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\OvertimeRequest;
use App\Modules\Attendance\Notifications\OvertimeRequestReviewed;
use App\Modules\Attendance\Notifications\OvertimeRequestSubmitted;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Services\NotificationDispatcher;
use App\Modules\HR\Models\LeaveRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Solicitudes de horas extra (informe QA 10/12/2026). Una sola decisión por día:
 * - La jefatura aprueba o rechaza la solicitud; si la jornada ya tiene horas extra por aprobar,
 *   la decisión se aplica ahí mismo, pagando lo menor entre lo aprobado y lo marcado.
 * - Si la jornada se cierra después (solicitud de un día futuro), la toma al quedar por aprobar
 *   (gancho en Attendance::booted).
 * - Si la jefatura revisa primero la jornada en Aprobaciones › Horas extra, las solicitudes
 *   pendientes de ese día quedan con la misma decisión (resolveFromDay).
 * Solo se pagan horas extra aprobadas (Attendance::payableOvertimeSql), como siempre.
 */
class OvertimeRequests
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Solicitudes que $user revisa: las de su equipo; toda la empresa con leave.approve_all (igual que OvertimeApproval) */
    public function approvable(User $user): Builder
    {
        return OvertimeRequest::query()
            ->when(! $user->can('leave.approve_all'), fn ($q) => $q->whereHas('employee', fn ($u) => $u->visibleTo($user)));
    }

    public function pendingCount(User $user): int
    {
        return $this->approvable($user)->where('status', OvertimeRequest::PENDING)->where('user_id', '!=', $user->id)->count();
    }

    /**
     * @param  array{work_date: string, start_time: string, end_time: string, reason: string}  $data
     *
     * @throws ValidationException
     */
    public function create(User $user, array $data): OvertimeRequest
    {
        $reason = trim((string) $data['reason']);
        $start = substr($data['start_time'], 0, 5);
        $end = substr($data['end_time'], 0, 5);
        $date = CarbonImmutable::parse($data['work_date'])->toDateString();
        $today = CarbonImmutable::now(tenant_timezone())->startOfDay();

        if (mb_strlen($reason) < OvertimeRequest::REASON_MIN) {
            throw ValidationException::withMessages(['reason' => 'Describe el motivo (mínimo ' . OvertimeRequest::REASON_MIN . ' caracteres).']);
        }
        if ($end <= $start) {
            throw ValidationException::withMessages(['end_time' => 'La hora de fin debe ser posterior a la hora de inicio.']);
        }
        if ($date < $today->subDays(OvertimeRequest::DAYS_BACK)->toDateString() || $date > $today->addDays(OvertimeRequest::DAYS_AHEAD)->toDateString()) {
            throw ValidationException::withMessages(['work_date' => 'Elige un día entre los últimos ' . OvertimeRequest::DAYS_BACK . ' y los próximos ' . OvertimeRequest::DAYS_AHEAD . ' días.']);
        }

        $request = DB::transaction(function () use ($user, $date, $start, $end, $reason) {
            // Una a la vez por persona: un doble toque no crea dos solicitudes cruzadas
            DB::table('users')->where('id', $user->id)->lockForUpdate()->value('id');

            $reviewed = Attendance::where('user_id', $user->id)->whereDate('work_date', $date)
                ->whereIn('overtime_status', [Attendance::OVERTIME_APPROVED, Attendance::OVERTIME_REJECTED])->exists();
            if ($reviewed) {
                throw ValidationException::withMessages(['work_date' => 'Las horas extra de ese día ya fueron revisadas por tu jefatura.']);
            }

            // whereTime normaliza HH:MM y HH:MM:SS (SQLite guarda la hora tal como llega)
            $overlaps = fn (Builder $q) => $q->whereTime('start_time', '<', $end . ':00')->whereTime('end_time', '>', $start . ':00');
            if ($overlaps(OvertimeRequest::activeOn($user->id, $date))->exists()) {
                throw ValidationException::withMessages(['start_time' => 'Ya tienes una solicitud de horas extra que se cruza con ese horario.']);
            }
            $permission = LeaveRequest::where('user_id', $user->id)->where('type', 'permission')
                ->whereIn('status', ['pending', 'approved'])->whereNotNull('start_time')
                ->overlapping($date, $date);
            if ($overlaps($permission)->exists()) {
                throw ValidationException::withMessages(['start_time' => 'Ese horario se cruza con un permiso por horas tuyo.']);
            }

            $minutes = (strtotime($end) - strtotime($start)) / 60;

            return OvertimeRequest::create([
                'tenant_id'  => $user->tenant_id,
                'user_id'    => $user->id,
                'work_date'  => $date,
                'start_time' => $start . ':00',
                'end_time'   => $end . ':00',
                'hours'      => round($minutes / 60, 2),
                'reason'     => mb_substr($reason, 0, 1000),
                'status'     => OvertimeRequest::PENDING,
            ]);
        });

        $this->audit->log('attendance.overtime_requested', $request, ['work_date' => $date, 'hours' => (float) $request->hours]);
        app(NotificationDispatcher::class)->notifyApprovers($request->tenant_id, $request->user_id,
            new OvertimeRequestSubmitted($request->loadMissing('employee')));

        return $request;
    }

    /**
     * @param  'approved'|'rejected'  $decision
     *
     * @throws ValidationException
     */
    public function review(OvertimeRequest $request, User $reviewer, string $decision, ?string $notes = null): void
    {
        if ((int) $request->user_id === (int) $reviewer->id) {
            throw ValidationException::withMessages(['decision' => 'No puedes aprobar tus propias horas extra.']);
        }
        if (! $request->isPending()) {
            throw ValidationException::withMessages(['decision' => 'La solicitud ya fue revisada.']);
        }
        if ($decision === OvertimeRequest::REJECTED && ! trim((string) $notes)) {
            throw ValidationException::withMessages(['notes' => 'Indica el motivo del rechazo.']);
        }

        $request->update([
            'status'       => $decision,
            'reviewed_by'  => $reviewer->id,
            'reviewed_at'  => now(),
            'review_notes' => $notes ? mb_substr(trim($notes), 0, 500) : null,
        ]);
        $action = $decision === OvertimeRequest::APPROVED ? 'attendance.overtime_request_approved' : 'attendance.overtime_request_rejected';
        $this->audit->log($action, $request, [
            'employee_id' => $request->user_id, 'work_date' => $request->work_date?->toDateString(), 'hours' => (float) $request->hours,
        ]);

        // Si la jornada ya tenía horas extra por aprobar, queda decidida ahora y su aviso (OvertimeReviewed) le
        // dice al colaborador cuántas horas se le pagan; si no, se le avisa de la solicitud.
        if (! $this->syncDay($request->user_id, $request->work_date->toDateString())) {
            app(NotificationDispatcher::class)->notifyEmployee($request->user_id, new OvertimeRequestReviewed($request));
        }
    }

    /** El colaborador retira su solicitud mientras está por revisar */
    public function cancel(OvertimeRequest $request): void
    {
        if (! $request->isPending()) {
            throw ValidationException::withMessages(['status' => 'Solo puedes cancelar solicitudes por revisar.']);
        }
        $request->update(['status' => OvertimeRequest::CANCELLED]);
    }

    /** Aplica a la jornada por aprobar de ese día lo decidido en sus solicitudes. true si la jornada cambió. */
    public function syncDay(int $userId, string $date): bool
    {
        $attendance = Attendance::where('user_id', $userId)->whereDate('work_date', $date)
            ->where('overtime_status', Attendance::OVERTIME_PENDING)->first();
        $values = $attendance ? $this->decisionFor($attendance) : null;

        return $values ? $attendance->update($values) : false;
    }

    /**
     * Lo que corresponde a una jornada con horas extra por aprobar según las solicitudes de su día, o null si
     * no tiene solicitudes o alguna sigue por revisar. Aprobadas: lo menor entre lo aprobado y lo marcado.
     */
    public function decisionFor(Attendance $attendance): ?array
    {
        $requests = OvertimeRequest::where('user_id', $attendance->user_id)
            ->whereDate('work_date', $attendance->work_date->toDateString())
            ->where('status', '!=', OvertimeRequest::CANCELLED)->orderBy('start_time')->get();

        if ($requests->isEmpty() || $requests->contains('status', OvertimeRequest::PENDING)) {
            return null;
        }

        $approved = $requests->where('status', OvertimeRequest::APPROVED);
        $last = $requests->sortBy('reviewed_at')->last();
        $ranges = $requests->map->rangeLabel()->join(', ');

        if ($approved->isEmpty()) {
            return [
                'overtime_status'         => Attendance::OVERTIME_REJECTED,
                'overtime_approved_hours' => null,
                'overtime_reviewed_by'    => $last->reviewed_by,
                'overtime_reviewed_at'    => now(),
                'overtime_review_notes'   => mb_substr("Solicitud rechazada ({$ranges}): " . $requests->pluck('review_notes')->filter()->join(' / '), 0, 500),
            ];
        }

        return [
            'overtime_status'         => Attendance::OVERTIME_APPROVED,
            'overtime_approved_hours' => round(min((float) $approved->sum('hours'), (float) $attendance->overtime_hours), 2),
            'overtime_reviewed_by'    => $last->reviewed_by,
            'overtime_reviewed_at'    => now(),
            'overtime_review_notes'   => mb_substr("Según solicitud aprobada ({$approved->map->rangeLabel()->join(', ')})", 0, 500),
        ];
    }

    /**
     * La jefatura revisó la jornada directo en Aprobaciones › Horas extra: sus solicitudes pendientes de ese
     * día quedan con la misma decisión, sin otro aviso (el de la jornada ya le llega al colaborador).
     */
    public function resolveFromDay(Attendance $attendance, User $reviewer, string $decision, ?string $notes): void
    {
        OvertimeRequest::where('user_id', $attendance->user_id)
            ->whereDate('work_date', $attendance->work_date->toDateString())
            ->where('status', OvertimeRequest::PENDING)
            ->get()
            ->each(fn (OvertimeRequest $r) => $r->forceFill([
                'status' => $decision, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(),
                'review_notes' => $notes ? mb_substr(trim($notes), 0, 500) : null,
            ])->saveQuietly());
    }
}
