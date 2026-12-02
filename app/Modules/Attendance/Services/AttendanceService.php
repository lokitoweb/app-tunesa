<?php

namespace App\Modules\Attendance\Services;

use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Attendance\Exceptions\AttendanceException;
use App\Modules\Attendance\Jobs\ReverseGeocodePunch;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\AttendancePunch;
use App\Modules\Core\Models\Branch;
use App\Modules\HR\Models\EmployeeShift;
use App\Modules\HR\Models\Holiday;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Models\Shift;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Attendance\Services\Attendance\AttendanceAlertNotifier;
use App\Modules\Attendance\Services\Attendance\PunchAttemptRecorder;
use App\Modules\Attendance\Services\Attendance\PunchData;
use App\Modules\Attendance\Services\Attendance\PunchResult;
use App\Modules\Attendance\Services\Attendance\SelfieStorage;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * AttendanceService
 *
 * Toda marcación (entrada, inicio/fin de descanso, salida), venga de un
 * endpoint individual, de sync-batch o de otro camino, entra por punch():
 *
 *  1. Idempotencia: el mismo client_uuid en la empresa devuelve el resultado
 *     existente (duplicate = true) y nunca crea dos veces.
 *  2. Controles: GPS simulado (mock_location_policy), precisión GPS, rostro,
 *     ventana offline, desfase de reloj (max_time_drift_seconds).
 *  3. En UNA transacción: el cambio en `attendances` + la fila inmutable de
 *     `attendance_punches` (con motivos de sospecha).
 *  4. Después del commit: geocodificación inversa (job) y avisos
 *     (fuera de horario / fuera de geocerca).
 *
 * Las columnas *_at de `attendances` guardan la hora de pared de la empresa;
 * la bitácora guarda horas UTC.
 */
class AttendanceService
{
    /** Jornada base sin turno asignado (horas) */
    public const MESSAGE_TRIP_CONTROLLED = 'Tu asistencia se registra en la Bitácora de viajes: no necesitas marcar en la app.';

    public const FULL_TIME_HOURS = 8.0;
    public const PART_TIME_HOURS = 4.0;

    /** El descanso fijo se descuenta solo en jornadas de más de 5 horas */
    public const FIXED_BREAK_MIN_SPAN_MINUTES = 300;

    private const TYPE_ORDER = ['clock_in' => 0, 'break_start' => 1, 'break_end' => 2, 'clock_out' => 3];

    /** Velocidad máxima creíble entre dos marcaciones (km/h) y distancia mínima para medirla (m) */
    private const MAX_TRAVEL_KMH    = 150;
    private const MIN_TRAVEL_METERS = 2000;

    /** Horas después de la salida esperada en que la jornada de ayer aún se puede cerrar (turno nocturno / horas extra) */
    // ponytail: margen fijo; hacerlo ajuste de empresa si alguien hace más de 6 h extra pasada su salida
    public const OVERNIGHT_GRACE_HOURS = 6;

    public function __construct(
        private readonly GeofenceService         $geofence,
        private readonly TenantContext           $tenantContext,
        private readonly AuditLogger             $audit,
        private readonly SelfieStorage           $selfies,
        private readonly AttendanceAlertNotifier $alerts,
        private readonly PunchAttemptRecorder    $attempts,
        private readonly ScheduleResolver        $schedules,
    ) {}

    // =========================================================================
    // PUNTO DE ENTRADA ÚNICO
    // =========================================================================

    /**
     * Un rechazo por regla de negocio (422: geocerca, ubicación simulada, GPS,
     * sin conexión...) queda en attendance_punch_attempts. Los conflictos de
     * estado (409/404: ya marcó, no hay jornada abierta) en línea son reintentos y no se registran;
     * sin conexión (C8) sí: la marca real llegó tarde y RR. HH. debe poder verla y corregir el día.
     *
     * @throws AttendanceException
     */
    public function punch(User $employee, PunchData $data): PunchResult
    {
        try {
            return $this->attemptPunch($employee, $data);
        } catch (AttendanceException $e) {
            if ($e->status() === 422 || ($data->isOffline() && in_array($e->status(), [404, 409], true))) {
                $this->attempts->record($employee, $data, $e);
            }

            throw $e;
        }
    }

    private function attemptPunch(User $employee, PunchData $data): PunchResult
    {
        $tenant   = $this->tenantContext->get();
        $settings = TenantSetting::forTenant($tenant);

        if ($data->clientUuid && ($existing = $this->findDuplicate($employee, $data->clientUuid))) {
            return $existing;
        }

        // Choferes (cargo con «Control por viajes»): no marcan; el supervisor registra sus viajes
        if ($employee->isTripControlled()) {
            throw new AttendanceException(self::MESSAGE_TRIP_CONTROLLED, 'TRIP_CONTROLLED', 422);
        }

        $serverTime = CarbonImmutable::now('UTC');
        $reasons    = [];

        // Contingencia (Mi espacio): sin teléfono ni GPS; el resto de reglas (orden, turno) se aplica igual
        if (! $data->isContingency()) {
            $this->enforceDeviceTrust($employee, $data, $settings, $reasons);
        }
        $at    = $this->resolveTime($data, $settings, $tenant);
        if (! $data->isContingency()) {
            $reasons = array_merge($reasons, $this->locationReasons($employee, $data, $serverTime));
        }
        $drift = $this->timeDrift($data, $serverTime);

        if ($drift !== null && abs($drift) > $settings->maxTimeDriftSeconds()) {
            $reasons[] = AttendancePunch::REASON_TIME_DRIFT;
        }
        if ($this->isStalePhoto($data)) {
            $reasons[] = AttendancePunch::REASON_STALE_PHOTO;
        }

        $selfie = $data->photo
            ? $this->selfies->store($data->photo, $employee->tenant_id, $employee->id, $data->type)
            : null;
        $photoPath = $selfie?->path;

        $context = [
            'employee'   => $employee,
            'data'       => $data,
            'settings'   => $settings,
            'tenant'     => $tenant,
            'at'         => $at,
            'serverTime' => $serverTime,
            'drift'      => $drift,
            'photoPath'  => $photoPath,
            'photoHash'  => $selfie?->sha256,
        ];

        try {
            /** @var PunchResult $result */
            $result = DB::transaction(fn () => $this->recordInTransaction($context, $reasons));
        } catch (UniqueConstraintViolationException $e) {
            $this->deletePhoto($photoPath);

            // Carrera: otra petición con el mismo client_uuid ganó
            if ($data->clientUuid && ($existing = $this->findDuplicate($employee, $data->clientUuid))) {
                return $existing;
            }

            // Carrera de dos entradas a la vez (índice único de attendances)
            if ($data->type === 'clock_in') {
                throw new AttendanceException('Ya registraste tu entrada hoy. Tu jornada está en curso.', 'ALREADY_CLOCKED_IN', 409);
            }

            throw $e;
        } catch (AttendanceException $e) {
            $this->deletePhoto($photoPath);

            if ($e->errorCode === 'GEOFENCE_VIOLATION') {
                $this->alerts->outsideGeofence($employee, $e->context, $data->type, rejected: true);
            }

            throw $e;
        } catch (\Throwable $e) {
            $this->deletePhoto($photoPath);

            throw $e;
        }

        $this->afterCommit($result);

        return $result;
    }

    // =========================================================================
    // TRANSACCIÓN: jornada + bitácora
    // =========================================================================

    private function recordInTransaction(array $c, array $reasons): PunchResult
    {
        /** @var PunchData $data */
        $data = $c['data'];

        // Una marcación a la vez por colaborador: bloquea su fila de users, que siempre existe
        // (un FOR UPDATE sobre la asistencia del día, que aún no existe, provoca deadlocks en MySQL).
        DB::table('users')->where('id', $c['employee']->id)->lockForUpdate()->value('id');

        [$attendance, $branch, $geo, $reasons] = match ($data->type) {
            'clock_in'    => $this->applyClockIn($c, $reasons),
            'break_start' => $this->applyBreakStart($c, $reasons),
            'break_end'   => $this->applyBreakEnd($c, $reasons),
            'clock_out'   => $this->applyClockOut($c, $reasons),
        };

        $reasons = array_values(array_unique($reasons));

        $punch = AttendancePunch::create([
            'tenant_id'              => $attendance->tenant_id,
            'attendance_id'          => $attendance->id,
            'user_id'                => $attendance->user_id,
            'branch_id'              => $branch?->id,
            'type'                   => $data->type,
            'client_uuid'            => $data->clientUuid,
            'latitude'               => $data->latitude,
            'longitude'              => $data->longitude,
            'accuracy_meters'        => $data->accuracyMeters,
            'distance_meters'        => $geo?->distanceMeters,
            'within_geofence'        => $geo?->isWithinGeofence,
            'device_time'            => $data->deviceTime,
            'server_time'            => $c['serverTime'],
            'time_drift_seconds'     => $c['drift'],
            'offline'                => $data->isOffline(),
            'offline_recorded_at'    => $data->offlineRecordedAt,
            'photo_path'             => $c['photoPath'],
            'photo_sha256'           => $c['photoHash'],
            'face_detected'          => $data->faceDetected,
            'mock_location_detected' => $data->isMocked,
            'suspicious'             => $reasons !== [],
            'suspicion_reasons'      => $reasons,
            'device_id'              => $data->deviceId,
            'device_os'              => $data->deviceOs,
            'app_version'            => $data->appVersion,
            'ip'                     => $data->ip,
            'contingency_id'         => $data->contingencyId,
        ]);

        if ($reasons !== [] && ! $attendance->is_suspicious) {
            $attendance->is_suspicious = true;
            $attendance->save();
        }

        if ($data->isOffline()) {
            $this->audit->log('attendance.offline_synced', $attendance, [
                'moment'      => $data->type,
                'punch_id'    => $punch->id,
                'recorded_at' => $c['at']->toIso8601String(),
                'synced_at'   => now()->toIso8601String(),
            ]);
        }

        if ($geo && ! $geo->isWithinGeofence && ! $geo->isEdge && $data->isClockEvent()) {
            $this->audit->log("attendance.{$data->type}_out_of_geofence", $attendance, $geo->toArray());
        }

        return new PunchResult($attendance->fresh()->load(['branch', 'shift']), $punch);
    }

    /** @return array{0: Attendance, 1: Branch, 2: GeofenceResult, 3: array} */
    private function applyClockIn(array $c, array $reasons): array
    {
        /** @var User $employee */
        $employee = $c['employee'];
        /** @var PunchData $data */
        $data = $c['data'];
        /** @var Carbon $at */
        $at    = $c['at'];
        $today = $this->clockInWorkDate($employee, $at, $c['tenant']->timezone);

        // Sin FOR UPDATE: la fila del colaborador ya está bloqueada (recordInTransaction). Bloquear
        // una asistencia que aún no existe toma un gap lock que, a la hora de entrada, cruza a
        // colaboradores vecinos en el índice único y provoca deadlocks entre personas distintas.
        $existing = Attendance::where('user_id', $employee->id)
            ->where('work_date', $today)
            ->first();

        if ($existing && ! is_null($existing->clock_in_at)) {
            throw new AttendanceException(
                'Ya registraste tu entrada hoy. '
                . ($existing->clock_out_at ? 'Tu jornada está completa.' : 'Tu jornada está en curso.'),
                'ALREADY_CLOCKED_IN',
                409,
            );
        }

        // Solo con turno programado ese día (o autorización de RRHH / Gerencia)
        $gate = app(ScheduleGate::class)->statusFor($employee, $today, $c['settings']);
        if (! $gate['can_clock_in']) {
            throw new AttendanceException(ScheduleGate::MESSAGE_NOT_SCHEDULED, 'NOT_SCHEDULED', 422);
        }

        [$assignment, $hasAssignments, $reference] = $this->getCurrentShift($employee, $today);

        // Itinerantes (choferes, relevos, técnicos): marcan en la sede donde estén o en ruta.
        // El resto, en la agencia del día (la programada si tiene varias asignadas)
        $branch = $employee->roaming_attendance_enabled && ! $data->isContingency()
            ? $this->roamingBranch($employee, $today, $data)
            : $this->dayBranch($employee, $today, $reference?->branch_id, $data);
        [$geo, $reasons] = $this->clockGeofence($c, $employee, $branch, $reasons);

        $shift = $assignment?->shift?->forDate($today);
        self::rejectBefore(self::clockInAllowedFrom($shift, $today, $c['tenant']->timezone, $c['settings']), $c, 'CLOCK_IN_TOO_EARLY',
            'Aún no es tu hora de entrada: podrás marcar desde las %s.');

        // schedule_v2 (HQ-02): sin horario ese día también es "fuera de programación", tenga o no asignaciones
        $judge = $hasAssignments || $this->schedules->enabled((int) $employee->tenant_id);
        if ($gate['unconfigured'] ?? false) {
            $reasons[] = AttendancePunch::REASON_NO_SCHEDULE; // C9 caso B
        } elseif ($judge && $this->isOutsideSchedule($assignment, $today, $at, $c['tenant']->timezone)) {
            $reasons[] = AttendancePunch::REASON_OUTSIDE_SCHEDULE;
        }

        $reasons = $this->faceReasons($data, $c['settings'], $reasons, $employee);

        $lateMinutes = $this->calculateLateMinutes($shift, $today, $c['tenant']->timezone, $at);

        $attributes = [
            'tenant_id'                => $employee->tenant_id,
            'user_id'                  => $employee->id,
            'branch_id'                => $branch->id,
            'shift_id'                 => $shift?->id,
            'work_date'                => $today,

            'clock_in_at'              => $at,
            'clock_in_latitude'        => $data->latitude,
            'clock_in_longitude'       => $data->longitude,
            'clock_in_distance_meters' => $geo?->distanceMeters,
            'clock_in_photo'           => $c['photoPath'],
            'clock_in_device_id'       => $data->deviceId ?? '',
            'clock_in_within_geofence' => $geo?->isWithinGeofence,
            'clock_in_meta'            => array_merge($data->meta(), [
                'geofence'    => $geo?->toArray(),
                'recorded_at' => $at->toIso8601String(),
            ], $this->offlineMeta($data->isOffline()), $reasons ? ['suspicion_reasons' => array_values(array_unique($reasons))] : []),
            'clock_in_accuracy_meters'    => $data->accuracyMeters,
            'clock_in_device_time'        => $data->deviceTime,
            'clock_in_time_drift_seconds' => $c['drift'],
            'clock_in_mock_location'      => $data->isMocked,
            'clock_in_face_detected'      => $data->faceDetected,
            'is_suspicious'               => $reasons !== [] || (bool) $existing?->is_suspicious,

            'status'       => $lateMinutes > 0 ? 'late' : 'present',
            'late_minutes' => $lateMinutes,
        ];

        if ($existing) {
            // Registro sin entrada (p. ej. una falta marcada antes por el comando): se completa
            $existing->fill($attributes)->save();
            $attendance = $existing;
        } else {
            $attendance = Attendance::create($attributes);
        }

        return [$attendance, $branch, $geo, $reasons];
    }

    /**
     * C6: una entrada dentro del turno nocturno de ayer (22:00–06:00, entra a las 00:15) es la jornada de ayer:
     * tardanza contra las 22:00 y sin falta en el día real. Fuera de ese intervalo, si ayer no le tocaba
     * o si ayer ya tiene entrada, es la jornada de hoy.
     */
    private function clockInWorkDate(User $employee, Carbon $at, string $timezone): string
    {
        $today     = $at->toDateString();
        $yesterday = $at->copy()->subDay()->toDateString();
        $shift     = $this->getCurrentShift($employee, $yesterday)[0]?->shift?->forDate($yesterday);
        $end       = self::scheduledEnd($shift, $yesterday, $timezone);
        if (! $end || $end->toDateString() !== $today || $at->gte($end)) {
            return $today;
        }
        $started = Attendance::where('user_id', $employee->id)->where('work_date', $yesterday)->whereNotNull('clock_in_at')->exists();

        return ! $started && app(ScheduleGate::class)->statusFor($employee, $yesterday)['scheduled'] ? $yesterday : $today;
    }

    /** @return array{0: Attendance, 1: ?Branch, 2: ?GeofenceResult, 3: array} */
    private function applyBreakStart(array $c, array $reasons): array
    {
        /** @var PunchData $data */
        $data = $c['data'];
        $at   = $c['at'];

        $attendance = $this->getOpenAttendanceOrFail($c['employee'], $at);

        if (! is_null($attendance->break_start_at)) {
            throw new AttendanceException('Ya iniciaste tu descanso.', 'BREAK_ALREADY_STARTED', 409);
        }

        // El turno programado del día manda (igual que el tablero de la app), no el que quedó al marcar
        $shift = $this->dayShift($c['employee'], $attendance->work_date->toDateString(), $attendance);
        if ($shift && ! $shift->break_allowed) {
            throw new AttendanceException('Tu turno no permite descansos.', 'BREAK_NOT_ALLOWED', 422);
        }

        if ($data->isOffline() && $at->lt($this->localTime($attendance->clock_in_at))) {
            throw new AttendanceException('El descanso sin conexión no puede ser anterior a tu entrada.', 'OFFLINE_BEFORE_CLOCK_IN', 422);
        }

        $geo = $this->breakGeofenceChecked($c, $attendance);

        $attendance->update([
            'break_start_at'        => $at,
            'break_start_latitude'  => $data->latitude,
            'break_start_longitude' => $data->longitude,
            'clock_in_meta'         => $this->withBreakMeta($attendance, 'start', $data, $at, $geo),
        ]);

        return [$attendance, $attendance->branch, $geo, $reasons];
    }

    /** @return array{0: Attendance, 1: ?Branch, 2: ?GeofenceResult, 3: array} */
    private function applyBreakEnd(array $c, array $reasons): array
    {
        /** @var PunchData $data */
        $data = $c['data'];
        $at   = $c['at'];

        $attendance = $this->getOpenAttendanceOrFail($c['employee'], $at);

        if (is_null($attendance->break_start_at)) {
            throw new AttendanceException('No has iniciado un descanso.', 'BREAK_NOT_STARTED', 409);
        }

        if (! is_null($attendance->break_end_at)) {
            throw new AttendanceException('Ya finalizaste tu descanso.', 'BREAK_ALREADY_ENDED', 409);
        }

        $breakStart = $this->localTime($attendance->break_start_at);
        if ($at->lt($breakStart)) {
            throw new AttendanceException('El fin del descanso no puede ser anterior a su inicio.', 'OFFLINE_OUT_OF_ORDER', 422);
        }

        $breakMinutes = (int) $breakStart->diffInMinutes($at);

        $shift = $attendance->shift?->forDate($attendance->work_date);

        // El fin del refrigerio se marca a su término o después, nunca antes. Una marca sin conexión
        // ya ocurrió en el celular: se registra tal cual para no perderla.
        $minimum = self::minimumBreakMinutes($shift, $c['settings']);
        // Con el límite de hora activo, el margen de la empresa (p. ej. 1 min antes); se descuenta igual el refrigerio completo
        $minimum = max(0, $minimum - ($c['settings']->punchTimeLimits()['break_end'] ?? 0));
        if (! $data->isOffline() && $breakMinutes < $minimum) {
            throw new AttendanceException(
                "Tu refrigerio es de {$minimum} min: podrás marcar el fin desde las " . hora($breakStart->copy()->addMinutes($minimum)) . '.',
                'BREAK_TOO_SHORT', 422);
        }
        if ($shift && $shift->break_allowed && $breakMinutes > $shift->break_duration_minutes) {
            logger()->info('Break excedido', [
                'user_id'       => $attendance->user_id,
                'limit_minutes' => $shift->break_duration_minutes,
                'taken_minutes' => $breakMinutes,
            ]);
        }

        $geo = $this->breakGeofenceChecked($c, $attendance);

        $attendance->update([
            'break_end_at'        => $at,
            'break_end_latitude'  => $data->latitude,
            'break_end_longitude' => $data->longitude,
            'break_minutes'       => $breakMinutes,
            'break_late_minutes'  => $this->calculateBreakLateMinutes($attendance->shift, $attendance->work_date->toDateString(), $c['tenant']->timezone, $at, $breakStart),
            'clock_in_meta'       => $this->withBreakMeta($attendance, 'end', $data, $at, $geo),
        ]);

        return [$attendance, $attendance->branch, $geo, $reasons];
    }

    /** @return array{0: Attendance, 1: Branch, 2: GeofenceResult, 3: array} */
    private function applyClockOut(array $c, array $reasons): array
    {
        /** @var PunchData $data */
        $data         = $c['data'];
        $clockOutTime = $c['at'];
        $employee     = $c['employee'];

        // La jornada abierta a la hora de la marcación (con o sin conexión; la de ayer si cruzó medianoche)
        $attendance = $this->getOpenAttendanceOrFail($employee, $clockOutTime);

        if ($data->isOffline() && $clockOutTime->lt($this->localTime($attendance->clock_in_at))) {
            throw new AttendanceException('La salida sin conexión no puede ser anterior a tu entrada.', 'OFFLINE_BEFORE_CLOCK_IN', 422);
        }

        $branch  = $attendance->branch;
        [$geo, $reasons] = $this->clockGeofence($c, $employee, $branch, $reasons);

        $shift = $attendance->shift?->forDate($attendance->work_date);
        self::rejectBefore(self::clockOutAllowedFrom($attendance->setRelation('user', $employee), $c['settings'], $c['tenant']->timezone), $c, 'CLOCK_OUT_TOO_EARLY',
            'Aún no es tu hora de salida: podrás marcarla desde las %s. Para salir antes, solicita un permiso en la app; con el permiso aprobado para hoy podrás marcar tu salida.');
        if (! $shift && in_array(AttendancePunch::REASON_NO_SCHEDULE, $attendance->punches()->where('type', 'clock_in')->first()?->suspicion_reasons ?? [], true)) {
            $reasons[] = AttendancePunch::REASON_NO_SCHEDULE; // C9 caso B: la salida del mismo día sin horario
        } elseif ($shift && $this->isOutsideShiftWindow($shift, $attendance->work_date->toDateString(), $clockOutTime, $c['tenant']->timezone)) {
            $reasons[] = AttendancePunch::REASON_OUTSIDE_SCHEDULE;
        }

        $reasons = $this->faceReasons($data, $c['settings'], $reasons, $employee);

        // Horas trabajadas (proporcionales a lo marcado). El descanso fijo del turno se
        // descuenta aunque no se marque; con "Refrigerio pagado" no se descuenta nada.
        [$workedHours, $overtimeHours, $dailyHours, $earlyExit] = $this->closedDayHours($employee, $c['tenant'], $shift, $attendance->work_date->toDateString(), $c['tenant']->timezone,
            $this->localTime($attendance->clock_in_at), $clockOutTime, (int) ($attendance->break_minutes ?? 0), $c['settings'],
            $attendance->break_start_at ? $this->localTime($attendance->break_start_at) : null,
            $attendance->break_end_at ? $this->localTime($attendance->break_end_at) : null);

        $attendance->update([
            'clock_out_at'              => $clockOutTime,
            'clock_out_latitude'        => $data->latitude,
            'clock_out_longitude'       => $data->longitude,
            'clock_out_distance_meters' => $geo?->distanceMeters,
            'clock_out_photo'           => $c['photoPath'],
            'clock_out_device_id'       => $data->deviceId ?? '',
            'clock_out_within_geofence' => $geo?->isWithinGeofence,
            'clock_out_meta'            => array_merge($data->meta(), [
                'geofence'    => $geo?->toArray(),
                'recorded_at' => $clockOutTime->toIso8601String(),
            ], $this->offlineMeta($data->isOffline()), $reasons ? ['suspicion_reasons' => array_values(array_unique($reasons))] : []),
            'clock_out_accuracy_meters'    => $data->accuracyMeters,
            'clock_out_device_time'        => $data->deviceTime,
            'clock_out_time_drift_seconds' => $c['drift'],
            'clock_out_mock_location'      => $data->isMocked,
            'clock_out_face_detected'      => $data->faceDetected,
            'worked_hours'   => $workedHours,
            'overtime_hours' => $overtimeHours,
            'early_exit_minutes' => $earlyExit,
            'overtime_status'         => Attendance::overtimeStatusFor($overtimeHours),
            'overtime_approved_hours' => null,
            'status'         => self::closedDayStatus($attendance->status === 'late', $workedHours, $dailyHours),
            // QA3-04: horario de 4 marcaciones y faltó la salida o el retorno del refrigerio
            'punches_incomplete' => (bool) $shift?->hasBreakWindow() && ($attendance->break_start_at === null || $attendance->break_end_at === null),
        ]);

        return [$attendance, $branch, $geo, $reasons];
    }

    // =========================================================================
    // CONTROLES
    // =========================================================================

    /**
     * No se marca antes de la hora del horario menos el margen de la empresa (Configuración › Reglas).
     * Sin límite ($from null) o sin conexión (la marca ya ocurrió en el celular) no se bloquea.
     */
    private static function rejectBefore(?Carbon $from, array $c, string $code, string $message): void
    {
        if ($from && ! $c['data']->isOffline() && $c['at']->lt($from)) {
            throw new AttendanceException(sprintf($message, hora($from)), $code, 422, ['allowed_from' => $from->toIso8601String()]);
        }
    }

    /** Desde qué hora se puede marcar la entrada (null = sin límite o sin horario ese día) */
    public static function clockInAllowedFrom(?Shift $shift, string $date, string $timezone, TenantSetting $settings): ?Carbon
    {
        $margin = $settings->punchTimeLimits()['clock_in'] ?? null;

        return $margin === null ? null : self::scheduledStart($shift, $date, $timezone)?->subMinutes($margin);
    }

    /**
     * Desde qué hora se puede marcar la salida de la jornada (null = sin límite, sin horario o con permiso
     * aprobado ese día). La misma respuesta bloquea la marcación y avisa en la app (/attendance/today).
     */
    public static function clockOutAllowedFrom(Attendance $attendance, TenantSetting $settings, string $timezone): ?Carbon
    {
        $margin = $settings->punchTimeLimits()['clock_out'] ?? null;
        $date   = $attendance->work_date->toDateString();
        $end    = $margin === null ? null : self::scheduledEnd($attendance->shift, $date, $timezone);
        if (! $end || ! $attendance->user || self::hasApprovedLeave($attendance->user, $date)) {
            return null;
        }

        return $end->subMinutes($margin);
    }

    /** Permiso, licencia o vacaciones aprobados que cubren la fecha: puede marcar su salida antes de hora */
    private static function hasApprovedLeave(User $employee, string $date): bool
    {
        return LeaveRequest::withoutGlobalScopes()
            ->where('user_id', $employee->id)
            ->where('status', 'approved')
            ->overlapping($date, $date)
            ->exists();
    }

    /**
     * GPS simulado, precisión y rostro. Rechaza (AttendanceException) o agrega
     * motivos de sospecha según la política de la empresa.
     */
    private function enforceDeviceTrust(User $employee, PunchData $data, TenantSetting $settings, array &$reasons): void
    {
        // Root, emulador, app modificada...: se acepta, pero RRHH la ve como sospechosa
        if ($data->deviceFlags) {
            $reasons[] = AttendancePunch::REASON_UNSAFE_DEVICE;
        }

        if ($data->isMocked) {
            if ($settings->mockLocationPolicy() === 'reject') {
                Log::warning('Marcación con ubicación simulada rechazada', [
                    'user_id'   => $employee->id,
                    'tenant_id' => $employee->tenant_id,
                    'device_id' => $data->deviceId,
                ]);

                throw new AttendanceException(
                    'Se detectó una ubicación simulada. Desactiva las apps de GPS falso para marcar.',
                    'MOCK_LOCATION_DETECTED',
                );
            }

            $reasons[] = AttendancePunch::REASON_MOCK_LOCATION;
        }

        // La app hace la detección de rostro; si informa que no hubo rostro, se rechaza
        if ($settings->face_detection_required && $data->faceDetected === false) {
            throw new AttendanceException(
                'No se detectó un rostro en la selfie. Toma la foto de frente y con buena luz.',
                'FACE_NOT_DETECTED',
            );
        }
    }

    /**
     * Precisión GPS máxima de la sede de la marcación (o de la empresa si la
     * sede no define la suya). Decisión automática, sin revisión manual:
     *  - precisión dentro del máximo → sigue;
     *  - precisión peor, pero todo el círculo de error (distancia + precisión)
     *    cae dentro del radio de la sede → es seguro que está en la sede: sigue;
     *  - si no → se rechaza (GPS_ACCURACY_TOO_LOW).
     */
    private function enforceAccuracy(PunchData $data, TenantSetting $settings, ?Branch $branch): void
    {
        $maxAccuracy = $branch ? $branch->maxGpsAccuracy($settings) : $settings->maxGpsAccuracy();
        if ($maxAccuracy <= 0 || $data->accuracyMeters === null || $data->accuracyMeters <= $maxAccuracy) {
            return;
        }

        if ($branch && $branch->latitude !== null && $branch->longitude !== null) {
            $distance = $this->geofence->calculateDistance($data->latitude, $data->longitude, (float) $branch->latitude, (float) $branch->longitude);
            if ($distance + $data->accuracyMeters <= (float) $branch->allowed_radius_meters) {
                return;
            }
        }

        $shown = rtrim(rtrim(number_format($data->accuracyMeters, 2, '.', ''), '0'), '.');

        throw new AttendanceException(
            "La precisión del GPS es baja ({$shown} m). Sal a un lugar despejado e intenta de nuevo.",
            'GPS_ACCURACY_TOO_LOW',
        );
    }

    /**
     * Señales de ubicación inventada contra las marcaciones anteriores del
     * colaborador (no rechazan, agregan motivos de sospecha):
     *  - IMPOSSIBLE_TRAVEL: desde la última marcación habría que moverse a más
     *    de MAX_TRAVEL_KMH (y más de MIN_TRAVEL_METERS, para no saltar con el ruido del GPS).
     *  - REPEATED_COORDINATES: las mismas coordenadas (±1 cm) que una marcación
     *    de otro día en los últimos 30 días; un GPS real nunca repite así.
     */
    private function locationReasons(User $employee, PunchData $data, CarbonImmutable $serverTime): array
    {
        $reasons = [];
        $at      = $data->isOffline() ? $data->offlineRecordedAt : $serverTime;

        $previous = AttendancePunch::withoutGlobalScopes()
            ->where('tenant_id', $employee->tenant_id)
            ->where('user_id', $employee->id)
            ->orderByDesc('server_time')
            ->first(['latitude', 'longitude', 'server_time', 'offline_recorded_at']);

        if ($previous && $previous->latitude !== null) {
            $meters  = $this->geofence->calculateDistance($data->latitude, $data->longitude, $previous->latitude, $previous->longitude);
            $before  = $previous->offline_recorded_at ?? $previous->server_time;
            $seconds = max(60, abs($at->getTimestamp() - $before->getTimestamp()));

            if ($meters > self::MIN_TRAVEL_METERS && ($meters / 1000) / ($seconds / 3600) > self::MAX_TRAVEL_KMH) {
                $reasons[] = AttendancePunch::REASON_IMPOSSIBLE_TRAVEL;
            }
        }

        $epsilon  = 0.0000001;
        $repeated = AttendancePunch::withoutGlobalScopes()
            ->where('tenant_id', $employee->tenant_id)
            ->where('user_id', $employee->id)
            ->whereBetween('latitude', [$data->latitude - $epsilon, $data->latitude + $epsilon])
            ->whereBetween('longitude', [$data->longitude - $epsilon, $data->longitude + $epsilon])
            ->where('server_time', '>=', $serverTime->subDays(30))
            ->where('server_time', '<', $at->setTimezone(tenant_timezone())->startOfDay()->utc())
            ->exists();

        if ($repeated) {
            $reasons[] = AttendancePunch::REASON_REPEATED_COORDINATES;
        }

        return $reasons;
    }

    /** Rostro exigido pero la app no informó el resultado → FACE_UNVERIFIED (no se rechaza) */
    private function faceReasons(PunchData $data, TenantSetting $settings, array $reasons, ?User $employee = null): array
    {
        // Sin selfie por su rol (attendance.mark_without_selfie) no hay rostro que verificar
        $selfieInPlay = $data->photo !== null || $settings->selfieRequiredFor($employee);

        if ($settings->face_detection_required && $selfieInPlay && $data->faceDetected === null) {
            $reasons[] = AttendancePunch::REASON_FACE_UNVERIFIED;
        }

        return $reasons;
    }

    /**
     * Hora efectiva de la marcación en la zona de la empresa: la del servidor,
     * o offline_recorded_at si la empresa permite offline y está dentro de
     * offline_max_hours.
     */
    private function resolveTime(PunchData $data, TenantSetting $settings, Tenant $tenant): Carbon
    {
        if (! $data->isOffline()) {
            return Carbon::now($tenant->timezone);
        }

        if (! $settings->offline_mode_enabled) {
            throw new AttendanceException('Tu empresa no permite registrar marcaciones sin conexión.', 'OFFLINE_NOT_ALLOWED');
        }

        $maxHours = max(1, (int) $settings->offline_max_hours);
        $at       = Carbon::instance($data->offlineRecordedAt->toDateTime())->setTimezone($tenant->timezone);

        if ($at->lt(Carbon::now($tenant->timezone)->subHours($maxHours))) {
            throw new AttendanceException(
                "La marcación sin conexión tiene más de {$maxHours} h. Pide a RRHH que la registre manualmente.",
                'OFFLINE_TOO_OLD',
            );
        }

        return $at;
    }

    /**
     * Desfase del reloj del teléfono (s, teléfono − servidor). En línea se usa
     * device_time; en una marcación offline device_time es de otro momento, así
     * que solo se mide con device_sent_at (reloj del teléfono al enviar).
     */
    private function timeDrift(PunchData $data, CarbonImmutable $serverTime): ?int
    {
        // En línea con device_sent_at (apps desde la Fase 2) se mide al enviar:
        // device_time es la hora de la selfie y su antigüedad no es desfase
        $reference = $data->isOffline() ? $data->deviceSentAt : ($data->deviceSentAt ?? $data->deviceTime);

        return $reference ? (int) round($reference->getTimestamp() - $serverTime->getTimestamp()) : null;
    }

    /**
     * Selfie vieja: en línea, entre la foto (device_time) y el envío
     * (device_sent_at) pasaron más de STALE_PHOTO_SECONDS. Las dos horas son
     * del teléfono, así que un reloj desfasado no la dispara. Sin conexión no
     * aplica (la foto se toma al marcar y se envía después).
     */
    private function isStalePhoto(PunchData $data): bool
    {
        if (! $data->photo || $data->isOffline() || ! $data->deviceTime || ! $data->deviceSentAt) {
            return false;
        }

        return $data->deviceSentAt->getTimestamp() - $data->deviceTime->getTimestamp() > AttendancePunch::STALE_PHOTO_SECONDS;
    }

    /**
     * Política de geocerca de la sede (o CompanyConfiguration::geofence_policy):
     * "reject" rechaza fuera del radio; "flag" acepta con motivo OUT_OF_GEOFENCE.
     * La zona de borde (GeofenceService::check) se acepta siempre con GEOFENCE_EDGE.
     */
    private function applyGeofencePolicy(GeofenceResult $result, User $employee, Branch $branch, array $reasons): array
    {
        if ($result->isWithinGeofence) {
            return $reasons;
        }

        // Zona de borde: la duda es de la precisión del GPS, se acepta observada
        if ($result->isEdge) {
            $reasons[] = AttendancePunch::REASON_GEOFENCE_EDGE;

            return $reasons;
        }

        if (! $branch->flagsOutOfGeofence()) {
            throw new AttendanceException($result->getMessage(), 'GEOFENCE_VIOLATION', 422, [
                'branch_id'       => $branch->id,
                'distance_meters' => $result->distanceMeters,
                'allowed_radius'  => $result->allowedRadius,
            ]);
        }

        $reasons[] = AttendancePunch::REASON_OUT_OF_GEOFENCE;

        return $reasons;
    }

    /**
     * ¿Fuera de la ventana del turno ± tolerancia? Con asignaciones pero ningún
     * turno ese día (día de descanso) también cuenta como fuera de horario.
     */
    private function isOutsideSchedule(?EmployeeShift $assignment, string $date, Carbon $at, string $timezone): bool
    {
        if (! $assignment?->shift || ! $assignment->worksOn(Carbon::parse($date))) {
            return true;
        }

        return $this->isOutsideShiftWindow($assignment->shift->forDate($date), $date, $at, $timezone);
    }

    private function isOutsideShiftWindow(Shift $shift, string $date, Carbon $at, string $timezone): bool
    {
        $shift = $shift->forDate($date);
        $grace = max(0, (int) $shift->grace_period_minutes);
        $start = Carbon::parse("{$date} {$shift->start_time}", $timezone);
        $end   = Carbon::parse("{$date} {$shift->end_time}", $timezone);

        if ($shift->crosses_midnight || $end->lte($start)) {
            $end->addDay();
        }

        $instant = $at->copy()->setTimezone($timezone);

        return $instant->lt($start->subMinutes($grace)) || $instant->gt($end->addMinutes($grace));
    }

    // =========================================================================
    // IDEMPOTENCIA
    // =========================================================================

    /**
     * La marcación de $employee con ese client_uuid, si llegó. También la usa la app para confirmar
     * una marca cuya respuesta no recibió (GET /api/attendance/punches/{client_uuid}), sin reenviar la foto.
     */
    public function findDuplicate(User $employee, string $clientUuid): ?PunchResult
    {
        $punch = AttendancePunch::withoutGlobalScopes()
            ->where('tenant_id', $employee->tenant_id)
            ->where('client_uuid', $clientUuid)
            ->first();

        if (! $punch) {
            return null;
        }

        if ((int) $punch->user_id !== (int) $employee->id) {
            throw new AttendanceException('Este identificador de marcación ya fue usado por otra persona.', 'CLIENT_UUID_CONFLICT', 409);
        }

        $attendance = Attendance::withTrashed()->with(['branch', 'shift'])->findOrFail($punch->attendance_id);

        return new PunchResult($attendance, $punch, duplicate: true);
    }

    // =========================================================================
    // DESPUÉS DEL COMMIT
    // =========================================================================

    private function afterCommit(PunchResult $result): void
    {
        try {
            // Sin ubicación (contingencia) no hay dirección que buscar
            if ($result->punch->latitude !== null) {
                ReverseGeocodePunch::dispatch($result->punch->id)->afterCommit();
            }
        } catch (\Throwable $e) {
            // Con la cola "sync" corre aquí: la dirección es informativa, nunca tumba la marcación
            Log::warning('No se pudo geocodificar la marcación: ' . $e->getMessage(), ['punch_id' => $result->punch->id]);
        }

        $reasons = $result->punch->suspicion_reasons ?? [];

        if (array_intersect([AttendancePunch::REASON_OUTSIDE_SCHEDULE, AttendancePunch::REASON_NO_SCHEDULE], $reasons)) {
            $this->alerts->outsideSchedule($result->attendance, $result->punch);
        }

        // Regla vigente 7: salida antes de la salida oficial → aviso al panel del supervisor.
        // Solo con schedule_v2: sin él, el "horario del día" puede ser el respaldo de otro día.
        $attendance = $result->attendance;
        if ($result->punch->type === 'clock_out' && $attendance->clock_out_at && $this->schedules->enabled((int) $attendance->tenant_id)) {
            $date = $attendance->work_date->toDateString();
            $minutes = $this->earlyExitMinutes($attendance->shift, $date, tenant_timezone(), $this->localTime($attendance->clock_out_at));
            if ($minutes > 0) {
                $this->alerts->earlyExit($attendance, $minutes, $this->scheduledEnd($attendance->shift, $date, tenant_timezone())->format('H:i'));
            }
        }

        // QA3-04: salió sin marcar la salida o el retorno del refrigerio (horario de 4 marcaciones) → RR. HH.
        if ($result->punch->type === 'clock_out' && $attendance->punches_incomplete) {
            $this->alerts->incompletePunches($attendance);
        }

        if (in_array(AttendancePunch::REASON_OUT_OF_GEOFENCE, $reasons, true)) {
            $this->alerts->outsideGeofence($result->attendance->user ?? User::find($result->punch->user_id), [
                'branch_id'       => $result->punch->branch_id,
                'distance_meters' => $result->punch->distance_meters,
                'allowed_radius'  => $result->attendance->branch?->allowed_radius_meters,
                'attendance_id'   => $result->attendance->id,
                'punch_id'        => $result->punch->id,
            ], $result->punch->type, rejected: false);
        }
    }

    // =========================================================================
    // HELPERS PRIVADOS
    // =========================================================================

    /**
     * Las columnas datetime guardan la hora de pared de la empresa sin zona;
     * Eloquent las lee en la zona de la app. Esto las reinterpreta en la zona
     * de la empresa para comparar y restar con now(tenant_timezone()).
     */
    private function localTime(Carbon $stored): Carbon
    {
        return Carbon::createFromFormat('Y-m-d H:i:s', $stored->format('Y-m-d H:i:s'), tenant_timezone());
    }

    /** Distancia a la sucursal en un descanso (informativa, no se exige geocerca) */
    private function breakGeofence(Attendance $attendance, PunchData $data): ?GeofenceResult
    {
        try {
            return $attendance->branch ? $this->geofence->check($data->latitude, $data->longitude, $attendance->branch) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Entrada / salida: precisión GPS y política de geocerca de la sede. En contingencia no hay
     * ubicación: no se mide (null = sin ubicación) y nunca se inventa una.
     *
     * @return array{0: ?GeofenceResult, 1: array}
     */
    private function clockGeofence(array $c, User $employee, Branch $branch, array $reasons): array
    {
        /** @var PunchData $data */
        $data = $c['data'];
        if ($data->isContingency()) {
            return [null, $reasons];
        }

        $this->enforceAccuracy($data, $c['settings'], $branch);
        // Sin precisión no se puede validar la lectura: se registra igual pero queda para revisión
        if ($data->accuracyMeters === null) {
            $reasons[] = AttendancePunch::REASON_ACCURACY_MISSING;
        }
        $geo = $this->geofence->check($data->latitude, $data->longitude, $branch, $data->accuracyMeters);
        if (! $employee->roaming_attendance_enabled) {
            $reasons = $this->applyGeofencePolicy($geo, $employee, $branch, $reasons);
        }

        return [$geo, $reasons];
    }

    /** Descanso: precisión y distancia a la sede, salvo en contingencia (sin ubicación) */
    private function breakGeofenceChecked(array $c, Attendance $attendance): ?GeofenceResult
    {
        if ($c['data']->isContingency()) {
            return null;
        }
        $this->enforceAccuracy($c['data'], $c['settings'], $attendance->branch);

        return $this->breakGeofence($attendance, $c['data']);
    }

    /** Datos del descanso en clock_in_meta.breaks.{start|end} */
    private function withBreakMeta(Attendance $attendance, string $moment, PunchData $data, Carbon $at, ?GeofenceResult $geo): array
    {
        $info = array_merge($data->meta(), ['recorded_at' => $at->toIso8601String()], $this->offlineMeta($data->isOffline()));
        if ($geo) {
            $info['distance_meters'] = $geo->distanceMeters;
        }

        $clockInMeta = $attendance->clock_in_meta ?? [];
        $clockInMeta['breaks'][$moment] = $info;

        return $clockInMeta;
    }

    /** Marca de sincronización: offline + cuándo llegó al servidor */
    private function offlineMeta(bool $offline): array
    {
        return $offline ? ['offline' => true, 'synced_at' => now()->toIso8601String()] : [];
    }

    private function deletePhoto(?string $path): void
    {
        if ($path) {
            try {
                $this->selfies->delete($path);
            } catch (\Throwable) {
                // Un archivo huérfano no debe ocultar el error original
            }
        }
    }

    /**
     * Jornada abierta a la hora $at: la del día, o la de ayer si sigue abierta y $at no pasó
     * OVERNIGHT_GRACE_HOURS de su salida esperada (turno nocturno, horas extra pasada la
     * medianoche). Quien olvidó marcar la salida ayer de día no arrastra esa jornada a hoy.
     */
    public static function openAttendanceAt(User $employee, Carbon $at, bool $lock = false): ?Attendance
    {
        $open = fn (string $day) => Attendance::where('user_id', $employee->id)
            ->where('work_date', $day)->whereNotNull('clock_in_at')->whereNull('clock_out_at')
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->with(['shift', 'user'])->first();

        if ($today = $open($at->toDateString())) {
            return $today;
        }
        $yesterday = $open($at->copy()->subDay()->toDateString());
        if (! $yesterday) {
            return null;
        }
        $lunch = (int) TenantSetting::forTenant($employee->tenant)->lunch_minutes;
        $limit = self::expectedClockOut($yesterday, $at->getTimezone(), $lunch)->addHours(self::OVERNIGHT_GRACE_HOURS);

        return $at->lt($limit) ? $yesterday : null;
    }

    /** Jornada abierta a la hora de la marcación (con bloqueo para evitar carreras). */
    private function getOpenAttendanceOrFail(User $employee, Carbon $at): Attendance
    {
        $attendance = self::openAttendanceAt($employee, $at, lock: true);

        if (! $attendance) {
            throw new AttendanceException(
                'No tienes una jornada abierta hoy. Primero debes marcar tu entrada.',
                'NO_OPEN_ATTENDANCE',
                404,
            );
        }

        return $attendance;
    }

    /**
     * Sede de la marcación de un itinerante: la sede activa de la empresa cuya
     * geocerca contiene el punto (la más cercana si hay varias). En ruta, fuera
     * de toda geocerca, queda en su sede base (o la más cercana si no tiene) y
     * la marcación guarda igual sus coordenadas y dirección.
     */
    private function roamingBranch(User $employee, string $date, PunchData $data): Branch
    {
        // ponytail: recorre las sedes de la empresa en PHP (decenas o cientos); índice espacial si fueran miles
        $nearest = Branch::where('is_active', true)->get()
            ->map(fn (Branch $b) => [$b, $this->geofence->check($data->latitude, $data->longitude, $b)])
            ->sortBy(fn (array $pair) => $pair[1]->distanceMeters)
            ->values();

        $inside = $nearest->first(fn (array $pair) => $pair[1]->isWithinGeofence);
        if ($inside) {
            return $inside[0];
        }

        try {
            return $this->getEmployeeBranchForToday($employee, $date);
        } catch (AttendanceException $e) {
            return $nearest->first()[0] ?? throw $e;
        }
    }

    /**
     * Agencia del día de quien no es itinerante (con varias agencias asignadas en su empresa):
     *  1. La de su día programado o su asignación semanal, si es una de sus agencias asignadas.
     *  2. Sin ella y con varias asignadas: la que contiene el punto (la más cercana).
     *  3. Si no, su principal; fuera de ella, la geocerca la rechaza como siempre.
     * Con una sola agencia es siempre esa (como antes). El Tablero en vivo usa la misma regla (dayBranchId).
     */
    private function dayBranch(User $employee, string $date, ?int $referenceBranchId, PunchData $data): Branch
    {
        $assigned = $this->assignedBranches($employee, $date);
        if ($assigned->isEmpty()) {
            return $this->getEmployeeBranchForToday($employee, $date); // lanza NO_BRANCH_ASSIGNED, mismo mensaje
        }

        if ($referenceBranchId && $assigned->contains('id', $referenceBranchId)) {
            return $assigned->firstWhere('id', $referenceBranchId);
        }
        if ($assigned->count() > 1 && $data->latitude !== null && $data->longitude !== null) {
            $inside = $assigned
                ->map(fn (Branch $b) => [$b, $this->geofence->check($data->latitude, $data->longitude, $b, $data->accuracyMeters)])
                ->filter(fn (array $pair) => $pair[1]->isWithinGeofence)
                ->sortBy(fn (array $pair) => $pair[1]->distanceMeters)
                ->first();
            if ($inside) {
                return $inside[0];
            }
        }

        return $assigned->first();
    }

    /**
     * Agencia del día para mostrar (sin ubicación): la del día programado o su asignación si es una
     * de sus agencias asignadas; si no, la principal (la primera de $assignedIds).
     *
     * @param  list<int>  $assignedIds  agencias asignadas, la principal primero
     */
    public static function dayBranchId(?int $referenceBranchId, array $assignedIds): ?int
    {
        return $referenceBranchId && in_array($referenceBranchId, $assignedIds, true) ? $referenceBranchId : ($assignedIds[0] ?? null);
    }

    /** Agencias activas vigentes del empleado para la fecha, la principal primero (sin fecha de inicio = desde siempre) */
    private function assignedBranches(User $employee, string $date): \Illuminate\Support\Collection
    {
        return $employee->branches()
            ->where(fn ($q) => $q->whereNull('employee_branch.assigned_from')->orWhere('employee_branch.assigned_from', '<=', $date))
            ->where(fn ($q) => $q->whereNull('employee_branch.assigned_until')->orWhere('employee_branch.assigned_until', '>=', $date))
            ->where('branches.is_active', true)
            ->orderByPivot('is_primary', 'desc')
            ->get();
    }

    /** Sucursal vigente del empleado para la fecha (principal primero). */
    private function getEmployeeBranchForToday(User $employee, string $date): Branch
    {
        $branch = $this->assignedBranches($employee, $date)->first();

        if (! $branch) {
            throw new AttendanceException(
                'No tienes ninguna sucursal asignada. Contacta a RRHH.',
                'NO_BRANCH_ASSIGNED',
                422,
            );
        }

        return $branch;
    }

    /**
     * Asignación de turno para la fecha (ScheduleResolver): la que toca ese día. Sin
     * schedule_v2, si ninguna aplica, la primera vigente (comportamiento anterior).
     *
     * @return array{0: ?EmployeeShift, 1: bool, 2: ?EmployeeShift}  [asignación para calcular, ¿tiene asignaciones vigentes?, asignación de referencia para la sede]
     */
    public function getCurrentShift(User $employee, string $date): array
    {
        $assignments = EmployeeShift::where('user_id', $employee->id)
            ->current($date)
            ->with('shift')
            ->get();

        $day = $this->schedules->resolve($assignments, Carbon::parse($date), ScheduleResolver::LEGACY_FIRST_WORKING,
            userId: $employee->id, tenantId: $employee->tenant_id);

        return [$day->assignment, $day->hasAssignments, $day->reference];
    }

    /** Minutos de tardanza contra la hora de entrada del turno (más la tolerancia). */
    public function calculateLateMinutes(?Shift $shift, string $date, string $timezone, ?Carbon $at = null): int
    {
        if (! $shift) {
            return 0;
        }

        $now = $at ?? Carbon::now($timezone);
        $shift = $shift->forDate($date);

        $expectedEntry = Carbon::parse("{$date} {$shift->start_time}", $timezone)
            ->addMinutes($shift->grace_period_minutes);

        if ($now->lessThanOrEqualTo($expectedEntry)) {
            return 0;
        }

        $scheduledEntry = Carbon::parse("{$date} {$shift->start_time}", $timezone);

        return (int) $scheduledEntry->diffInMinutes($now);
    }

    /**
     * QA3-04: retorno tardío del refrigerio, con la misma regla que la tardanza de entrada:
     * pasada la tolerancia del turno se cuentan todos los minutos desde la hora de retorno.
     * Solo en horarios de 4 marcaciones (con hora fija de retorno).
     * Si salió al refrigerio después de la hora del horario, su retorno se corre lo mismo: el sistema
     * no le deja marcar el fin antes de cumplir el refrigerio, así que no se le cuenta tardanza por eso.
     */
    public function calculateBreakLateMinutes(?Shift $shift, string $date, string $timezone, Carbon $returnedAt, ?Carbon $breakStartedAt = null): int
    {
        $shift = $shift?->forDate($date);
        if (! $shift?->hasBreakWindow()) {
            return 0;
        }

        $scheduledReturn = Carbon::parse("{$date} {$shift->break_end_time}", $timezone);
        // Turno nocturno: el retorno puede caer al día siguiente de la entrada
        if (substr((string) $shift->break_end_time, 0, 5) < substr((string) $shift->start_time, 0, 5)) {
            $scheduledReturn->addDay();
        }
        $ownReturn = $breakStartedAt?->copy()->addMinutes(self::minimumBreakMinutes($shift, null));
        if ($ownReturn?->greaterThan($scheduledReturn)) {
            $scheduledReturn = $ownReturn;
        }

        // La tolerancia del horario es solo para la entrada; el retorno tiene la suya (0 por defecto)
        if ($returnedAt->lessThanOrEqualTo($scheduledReturn->copy()->addMinutes(max(0, (int) $shift->break_grace_minutes)))) {
            return 0;
        }

        return (int) $scheduledReturn->diffInMinutes($returnedAt);
    }

    /**
     * Minutos de descanso a descontar: el mayor entre lo marcado y el descanso fijo
     * (el del turno, o el de la empresa si no hay turno). El fijo solo aplica si la
     * jornada pasó de FIXED_BREAK_MIN_SPAN_MINUTES: un medio turno no lo tiene.
     */
    public function breakToDeduct(int $totalMinutes, int $markedMinutes, ?Shift $shift, TenantSetting $settings): int
    {
        $fixed = $shift
            ? ($shift->break_allowed ? (int) $shift->break_duration_minutes : 0)
            : (int) $settings->lunch_minutes;

        return max($markedMinutes, $totalMinutes > self::FIXED_BREAK_MIN_SPAN_MINUTES ? $fixed : 0);
    }

    /** Jornada base: la del turno; sin turno, 8 h (tiempo completo) o 4 h (medio tiempo) */
    /** Salida oficial del horario del día, en hora local de la empresa (día siguiente si cruza medianoche) */
    /** Hora de entrada del horario ese día, en la zona de la empresa (null sin horario) */
    public static function scheduledStart(?Shift $shift, string $date, string $timezone): ?Carbon
    {
        $shift = $shift?->forDate($date);

        return $shift?->start_time ? Carbon::parse("{$date} {$shift->start_time}", $timezone) : null;
    }

    public static function scheduledEnd(?Shift $shift, string $date, string $timezone): ?Carbon
    {
        $shift = $shift?->forDate($date);
        if (! $shift?->start_time || ! $shift->end_time) {
            return null;
        }
        $start = Carbon::parse("{$date} {$shift->start_time}", $timezone);
        $end   = Carbon::parse("{$date} {$shift->end_time}", $timezone);

        return ($shift->crosses_midnight || $end->lte($start)) ? $end->addDay() : $end;
    }

    /** Regla vigente 7: minutos que salió antes de la salida oficial (0 si salió a tiempo o no hay horario) */
    public static function earlyExitMinutes(?Shift $shift, string $date, string $timezone, Carbon $out): int
    {
        $end = self::scheduledEnd($shift, $date, $timezone);

        return $end && $out->lt($end) ? (int) $out->diffInMinutes($end) : 0;
    }

    /**
     * Horas extra de la jornada. Con hours_v2 (regla vigente 10): solo lo marcado después de la
     * salida oficial del horario, sin pasar de lo trabajado. Sin horario ese día (no hay salida
     * oficial) o sin hours_v2: horas trabajadas sobre la jornada base, como antes.
     */
    public function overtimeHours(?Shift $shift, string $date, string $timezone, Carbon $out, float $workedHours, float $baseHours, bool $afterOfficialExit, ?int $tenantId = null): float
    {
        // Regla del día en Feriados y días especiales: todo es hora extra, o desde una hora fija (p. ej. 24/12 desde la 1 pm)
        $day = $tenantId ? Holiday::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('date', $date)->first(['overtime_rule', 'overtime_from']) : null;
        if ($day?->overtime_rule === 'all') {
            return round($workedHours, 2);
        }
        if ($day?->overtime_rule === 'after' && $day->overtime_from) {
            return self::minutesAfter(Carbon::parse("{$date} {$day->overtime_from}", $timezone), $out, $workedHours);
        }

        $end = $afterOfficialExit ? self::scheduledEnd($shift, $date, $timezone) : null;
        if (! $end) {
            return max(0, round($workedHours - $baseHours, 2));
        }

        return self::minutesAfter($end, $out, $workedHours);
    }

    /**
     * Horas desde $from hasta la salida, en minutos completos (como las horas trabajadas) y sin pasar de lo trabajado.
     * Carbon 3 mide los minutos con decimales: salir a las 23:00:40 no es 1 minuto de hora extra.
     */
    private static function minutesAfter(Carbon $from, Carbon $out, float $workedHours): float
    {
        $minutes = (int) floor(max(0, $from->diffInMinutes($out, false)));

        return round(min(Attendance::minutes($workedHours), $minutes) / 60, 2);
    }

    /** Duración del refrigerio: la del turno (o su ventana fija); sin turno, la de la empresa */
    public static function minimumBreakMinutes(?Shift $shift, ?TenantSetting $settings): int
    {
        if (! $shift) {
            return max(0, (int) $settings?->lunch_minutes);
        }
        if ((int) $shift->break_duration_minutes > 0) {
            return (int) $shift->break_duration_minutes;
        }

        if (! $shift->hasBreakWindow()) {
            return 0;
        }
        $minutes = (int) Carbon::parse($shift->break_start_time)->diffInMinutes(Carbon::parse($shift->break_end_time), false);

        return $minutes < 0 ? $minutes + 1440 : $minutes;
    }

    public static function baseDailyHours(?Shift $shift, User $employee): float
    {
        if ($shift && (float) $shift->daily_hours > 0) {
            return (float) $shift->daily_hours;
        }

        return $employee->contract_type === 'part_time' ? self::PART_TIME_HOURS : self::FULL_TIME_HOURS;
    }

    /**
     * Hora de salida esperada de una jornada, en la zona de la empresa: el fin del
     * turno de ese día (día siguiente si cruza medianoche); sin turno, entrada +
     * jornada base + descanso fijo. La usan el recordatorio de salida y la app
     * (aviso de jornada incompleta al marcar salida).
     */
    public static function expectedClockOut(Attendance $attendance, \DateTimeZone|string $tz, int $lunchMinutes): Carbon
    {
        $day   = $attendance->work_date->toDateString();
        $shift = $attendance->shift?->forDate($day);

        if ($shift?->start_time && $shift->end_time) {
            $start = Carbon::parse("{$day} {$shift->start_time}", $tz);
            $end   = Carbon::parse("{$day} {$shift->end_time}", $tz);

            return $shift->crosses_midnight || $end->lte($start) ? $end->addDay() : $end;
        }

        $hours = self::baseDailyHours($shift, $attendance->user);
        $break = $hours * 60 > self::FIXED_BREAK_MIN_SPAN_MINUTES ? $lunchMinutes : 0;

        // La hora se guarda en hora local de la empresa
        return Carbon::createFromFormat('Y-m-d H:i:s', $attendance->clock_in_at->format('Y-m-d H:i:s'), $tz)->addMinutes((int) round($hours * 60) + $break);
    }

    /**
     * Horas de una jornada cerrada: única fórmula para la salida marcada en la app y la edición manual
     * (RR. HH.). Descuenta el descanso (salvo refrigerio pagado) y calcula horas extra sobre la jornada base.
     *
     * @return array{0: float, 1: float, 2: float, 3: int} [horas trabajadas, horas extra, jornada base, minutos de salida anticipada]
     */
    public function closedDayHours(User $employee, ?Tenant $tenant, ?Shift $shift, string $date, string $tz, Carbon $in, Carbon $out, int $markedBreakMinutes, TenantSetting $settings, ?Carbon $breakStart = null, ?Carbon $breakEnd = null): array
    {
        // Lo marcado antes de la hora de entrada no es jornada: se cuenta desde la entrada del horario.
        // Quien llega tarde cuenta desde que llegó (su tardanza se calcula aparte, igual que siempre).
        $start = self::scheduledStart($shift, $date, $tz);
        if ($start && $in->lt($start) && $start->lt($out)) {
            // La parte del refrigerio anterior a la entrada ya quedó fuera de la jornada: no se descuenta dos veces
            if ($breakStart && $breakEnd) {
                $markedBreakMinutes = max(0, $markedBreakMinutes - (int) max(0, $breakStart->max($in)->diffInMinutes($breakEnd->min($start), false)));
            }
            $in = $start;
        }
        $total  = (int) $in->diffInMinutes($out);
        $deduct = $settings->lunch_paid ? 0 : $this->breakToDeduct($total, $markedBreakMinutes, $shift, $settings);
        // C7: en horario partido la pausa entre tramos no es refrigerio ni se trabaja, aunque falten las marcas del medio.
        // Se descuenta solo la parte de la pausa que cae dentro de lo marcado (o lo marcado como pausa), nunca la pausa
        // entera como descanso fijo (su duración puede ser mayor que lo trabajado: 405 min en 06:30–11:45 · 18:30–21:30).
        // Quien trabajó solo el 1.er tramo (06:48–12:07) tiene 4 h 57 (hasta el fin del tramo, 11:45), no 0.
        if ($shift?->isSplit()) {
            $gapStart = Carbon::parse("{$date} {$shift->break_start_time}", $tz);
            $gapEnd   = Carbon::parse("{$date} {$shift->break_end_time}", $tz);
            $gapEnd->lte($gapStart) && $gapEnd->addDay();
            $deduct = max($markedBreakMinutes, (int) max(0, $gapStart->max($in)->diffInMinutes($gapEnd->min($out), false)));
        }
        $worked = round(max(0, $total - $deduct) / 60, 2);
        $base   = self::baseDailyHours($shift, $employee);

        return [$worked, $this->overtimeHours($shift, $date, $tz, $out, $worked, $base, AttendanceFlags::enabled($tenant, 'hours_v2'), (int) $employee->tenant_id), $base,
            self::earlyExitMinutes($shift, $date, $tz, $out)];
    }

    /**
     * Turno con el que se juzga una jornada: el programado para esa fecha (Programación de horarios o asignación).
     * El turno guardado en la jornada es solo el del momento en que se registró: si después RR. HH. cambió la
     * programación, manda la programación. Sin ninguna programación ni asignación, se usa el guardado.
     */
    public function dayShift(User $employee, string $date, ?Attendance $record = null): ?Shift
    {
        [$assignment, $hasAssignments] = $this->getCurrentShift($employee, $date);
        $programmed = $hasAssignments || $this->schedules->enabled((int) $employee->tenant_id);

        return ($programmed ? $assignment?->shift : $record?->shift)?->forDate($date);
    }

    /**
     * Recalcula una jornada marcada con el turno vigente de su fecha (dayShift): turno, tardanza, horas,
     * horas extra, salida anticipada y estado, con las mismas fórmulas que al marcar. Si cambian las horas
     * extra vuelven a quedar por aprobar, igual que en la corrección manual; con $keepReviewedOvertime las ya aprobadas o
     * rechazadas no se tocan (procesos por lote). Devuelve los cambios (vacío = nada cambió).
     */
    public function refreshDay(Attendance $attendance, bool $keepReviewedOvertime = false): array
    {
        $employee = $attendance->user;
        if (! $employee || ! $attendance->clock_in_at) {
            return [];
        }
        $date  = $attendance->work_date->toDateString();
        $tz    = tenant_timezone();
        $shift = $this->dayShift($employee, $date, $attendance);
        $in    = $this->localTime($attendance->clock_in_at);
        $late  = $this->calculateLateMinutes($shift, $date, $tz, $in);

        $values = ['shift_id' => $shift?->id, 'late_minutes' => $late];
        if ($attendance->break_end_at) {
            $values['break_late_minutes'] = $this->calculateBreakLateMinutes($shift, $date, $tz, $this->localTime($attendance->break_end_at),
                $attendance->break_start_at ? $this->localTime($attendance->break_start_at) : null);
        }
        // Solo estados calculados: una falta justificada, vacaciones u otro estado puesto por RR. HH. se respeta
        $worked = in_array($attendance->status, ['present', 'late', 'half_day'], true);
        if ($attendance->clock_out_at) {
            [$hours, $overtime, $base, $earlyExit] = $this->closedDayHours($employee, $employee->tenant, $shift, $date, $tz, $in,
                $this->localTime($attendance->clock_out_at), (int) ($attendance->break_minutes ?? 0), TenantSetting::forTenant($employee->tenant),
                $attendance->break_start_at ? $this->localTime($attendance->break_start_at) : null,
                $attendance->break_end_at ? $this->localTime($attendance->break_end_at) : null);
            $values += [
                'worked_hours' => $hours, 'overtime_hours' => $overtime, 'early_exit_minutes' => $earlyExit,
                'punches_incomplete' => (bool) $shift?->hasBreakWindow() && ($attendance->break_start_at === null || $attendance->break_end_at === null),
            ];
            if ($worked) {
                $values['status'] = self::closedDayStatus($late > 0, $hours, $base);
            }
            $reviewed = in_array($attendance->overtime_status, [Attendance::OVERTIME_APPROVED, Attendance::OVERTIME_REJECTED], true);
            if ($keepReviewedOvertime && $reviewed) {
                unset($values['overtime_hours']); // ya revisadas por RR. HH.: no se cambian solas
            } elseif (abs((float) $attendance->overtime_hours - $overtime) >= 0.01) {
                $values += ['overtime_status' => Attendance::overtimeStatusFor($overtime), 'overtime_approved_hours' => null,
                    'overtime_reviewed_by' => null, 'overtime_reviewed_at' => null, 'overtime_review_notes' => null];
            }
        } elseif ($worked) {
            $values['status'] = $late > 0 ? 'late' : 'present';
        }

        $attendance->fill($values);
        $changes = $attendance->getDirty();
        if ($changes) {
            $attendance->save();
        }

        return $changes;
    }

    /** Estado de una jornada cerrada: tardanza, media jornada (menos del 60 % de la base) o presente */
    public static function closedDayStatus(bool $late, float $workedHours, float $dailyHours): string
    {
        return $late ? 'late' : ($workedHours < $dailyHours * 0.60 ? 'half_day' : 'present');
    }

    /** Orden de procesamiento de sync-batch para marcaciones con la misma hora */
    public static function typeOrder(string $type): int
    {
        return self::TYPE_ORDER[$type] ?? 9;
    }
}
