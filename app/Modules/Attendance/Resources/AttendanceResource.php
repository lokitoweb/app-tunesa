<?php

namespace App\Modules\Attendance\Resources;

use App\Modules\Attendance\Support\DayStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * AttendanceResource — Serializa un registro de asistencia.
 * La app móvil usa esto para mostrar el estado actual de la jornada.
 */
class AttendanceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'work_date'  => $this->work_date?->toDateString(),
            'status'     => $this->status,
            'status_label' => $this->getStatusLabel(),
            // Horario partido: la pausa se nombra fin del 1.er tramo / inicio del 2.º (como en la app)
            'is_split'     => (bool) $this->shift?->forDate($this->work_date)?->isSplit(),

            // Estado de la jornada
            'is_open'       => $this->isOpen(),
            'is_complete'   => $this->isComplete(),
            'is_on_break'   => $this->isOnBreak(),
            'is_suspicious' => (bool) $this->is_suspicious,

            // Clock-In
            'clock_in' => $this->when($this->clock_in_at, [
                'time'                => $this->clock_in_at?->toTimeString(),
                'timestamp'           => $this->clock_in_at?->toIso8601String(),
                'latitude'            => (float) $this->clock_in_latitude,
                'longitude'           => (float) $this->clock_in_longitude,
                'distance_meters'     => $this->clock_in_distance_meters,
                'within_geofence'     => $this->clock_in_within_geofence,
                'photo_url'           => app(\App\Modules\Attendance\Services\AttendanceEvidence::class)->photoUrl($this->resource, 'in'),
            ]),

            // Break
            'break' => [
                'start_time'     => $this->break_start_at?->toTimeString(),
                'end_time'       => $this->break_end_at?->toTimeString(),
                'duration_min'   => $this->break_minutes,
            ],

            // Clock-Out
            'clock_out' => $this->when($this->clock_out_at, [
                'time'            => $this->clock_out_at?->toTimeString(),
                'timestamp'       => $this->clock_out_at?->toIso8601String(),
                'latitude'        => (float) $this->clock_out_latitude,
                'longitude'       => (float) $this->clock_out_longitude,
                'distance_meters' => $this->clock_out_distance_meters,
                'within_geofence' => $this->clock_out_within_geofence,
                'photo_url'       => app(\App\Modules\Attendance\Services\AttendanceEvidence::class)->photoUrl($this->resource, 'out'),
            ]),

            // Cálculos de tiempo
            'summary' => [
                'late_minutes'    => $this->late_minutes,
                'break_minutes'   => $this->break_minutes,
                'worked_hours'    => (float) $this->worked_hours,
                // Jornada con tope (8 h) y lo que se paga (jornada + extra aprobadas)
                'regular_hours'   => $this->resource->regularHours(),
                'payable_hours'   => $this->resource->payableHours(),
                'overtime_hours'  => (float) $this->overtime_hours,
                // Aprobación por jefatura: null (no aplica) | pending | approved | rejected
                'overtime_status'         => $this->overtime_status,
                'overtime_approved_hours' => $this->overtime_approved_hours !== null ? (float) $this->overtime_approved_hours : null,
            ],

            // Justificación
            'justification' => [
                'status'  => $this->justification_status,
                'notes'   => $this->notes,
                'has_file'=> (bool) $this->justification_file,
                // Tratamiento elegido por RR. HH. al aprobar: true con goce, false sin goce, null sin clasificar / no aplica
                'paid'    => $this->justification_paid,
                'minutes' => $this->resource->justifiedMinutes(),
                'incident'=> $this->incidentLabel(),
            ],
            'early_exit_minutes' => (int) $this->early_exit_minutes,

            // Relaciones cargadas
            'user' => $this->whenLoaded('user', fn() => $this->user ? [
                'id'        => $this->user->id,
                'full_name' => $this->user->full_name,
            ] : null),

            'branch' => $this->whenLoaded('branch', fn() => [
                'id'   => $this->branch->id,
                'name' => $this->branch->name,
                'code' => $this->branch->code,
            ]),

            'shift' => $this->whenLoaded('shift', fn() => [
                'id'         => $this->shift->id,
                'name'       => $this->shift->name,
                'start_time' => $this->shift->forDate($this->work_date)->start_time,
                'end_time'   => $this->shift->forDate($this->work_date)->end_time,
            ]),
        ];
    }

    private function getStatusLabel(): string
    {
        // C9: sin horario no hay puntualidad; la app muestra lo mismo que el panel
        if (in_array(\App\Modules\Attendance\Models\AttendancePunch::REASON_NO_SCHEDULE, $this->resource->suspicionReasons(), true)) {
            return \App\Modules\Core\Support\Labels::enum('suspicion_reason', \App\Modules\Attendance\Models\AttendancePunch::REASON_NO_SCHEDULE);
        }

        // Etiquetas únicas de estado (QA Ronda 2, RP-03)
        return DayStatus::label(DayStatus::fromRecord($this->status));
    }
}
