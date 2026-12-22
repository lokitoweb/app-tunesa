<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Services\Reports\AttendanceReportService;
use App\Modules\Attendance\Services\Reports\ReportFilters;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\TenantContext;
use App\Modules\HR\Models\EmployeeShift;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Models\Shift;
use App\Modules\Payroll\Services\PayrollExportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Faltas y tiempos justificados (decisión del propietario, 11/2026): las horas trabajadas quedan separadas de
 * las justificadas; RR. HH. elige con / sin goce al aprobar (sin valor por defecto); vacaciones y descanso médico
 * siempre con goce; tardanza o salida anticipada justificada no convierte el día en falta ni cuenta como tardanza.
 */
class JustifiedTimeTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $acme;
    private User $hr;
    private User $emp;
    private int $branchId;
    private ?User $admin = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->travelTo(Carbon::parse('2026-10-20 12:00', 'America/Lima'));
        $this->acme = $this->makeTenant('acme');
        app(TenantContext::class)->set($this->acme);
        $this->hr = $this->makeUser($this->acme, 'hr_manager');
        $this->emp = $this->makeUser($this->acme, 'employee', ['employee_code' => 'E1']);
        $this->branchId = $this->makeBranch($this->acme)->id;
        $this->emp->branches()->attach($this->branchId, ['is_primary' => true]);
        $shift = Shift::create(['tenant_id' => $this->acme->id, 'name' => 'L-V', 'start_time' => '08:00', 'end_time' => '17:00',
            'daily_hours' => 8, 'working_days' => [1, 2, 3, 4, 5]]);
        EmployeeShift::create(['tenant_id' => $this->acme->id, 'user_id' => $this->emp->id, 'shift_id' => $shift->id,
            'branch_id' => $this->branchId, 'effective_from' => '2026-01-01', 'is_active' => true]);
    }

    private function day(string $date, array $attrs): Attendance
    {
        return Attendance::create($attrs + ['tenant_id' => $this->acme->id, 'user_id' => $this->emp->id, 'branch_id' => $this->branchId,
            'work_date' => $date, 'justification_status' => 'pending', 'notes' => 'Motivo']);
    }

    /** Buscador de Aprobaciones: por nombre en cualquier orden, código o documento, en las cuatro pestañas */
    public function test_approvals_are_searched_by_person_in_every_tab(): void
    {
        $this->emp->update(['first_name' => 'José Juan', 'last_name' => 'Acosta González', 'document_number' => '70112233']);
        $other = $this->makeUser($this->acme, 'employee', ['first_name' => 'Rosa', 'last_name' => 'Quispe', 'employee_code' => 'E2']);
        foreach ([$this->emp, $other] as $i => $person) {
            $this->day('2026-10-05', ['user_id' => $person->id, 'status' => 'late', 'late_minutes' => 284, 'justification_status' => 'approved',
                'clock_in_at' => '2026-10-05 11:14:00', 'overtime_status' => 'approved', 'overtime_hours' => 1, 'overtime_approved_hours' => 1]);
            LeaveRequest::create(['tenant_id' => $this->acme->id, 'user_id' => $person->id, 'type' => 'permission', 'status' => 'approved',
                'start_date' => '2026-10-06', 'end_date' => '2026-10-06', 'days' => 1, 'reason' => 'Trámite']);
            \App\Modules\Attendance\Models\OvertimeRequest::create(['tenant_id' => $this->acme->id, 'user_id' => $person->id, 'work_date' => '2026-10-05',
                'start_time' => '17:00', 'end_time' => '18:00', 'hours' => 1, 'reason' => 'Cierre de caja', 'status' => 'approved']);
        }
        $this->actingAs($this->makeUser($this->acme, 'company_admin'));

        foreach (['leave', 'justifications', 'overtime', 'overtime_requests'] as $tab) {
            $url = "/approvals?tab={$tab}&status=approved&search=";
            $this->get($url)->assertOk()->assertSee('E1')->assertSee('E2');
            foreach (['acosta', 'Acosta, José', 'E1', '70112233'] as $term) {
                $this->get($url . urlencode($term))->assertOk()->assertSee('Acosta González')->assertDontSee('Quispe');
            }
            $this->get($url . 'nadie')->assertOk()->assertSee('Sin resultados para «nadie»', false)->assertDontSee('Quispe');
        }
    }

    public function test_every_kind_of_justified_time_is_counted_once_and_with_its_treatment(): void
    {
        $absentUnjustified = $this->day('2026-10-05', ['status' => 'absent', 'justification_status' => 'none']);
        $absentPaid = $this->day('2026-10-06', ['status' => 'absent']);
        $absentUnpaid = $this->day('2026-10-07', ['status' => 'absent']);
        $latePaid = $this->day('2026-10-08', ['status' => 'late', 'clock_in_at' => '2026-10-08 08:30:00', 'clock_out_at' => '2026-10-08 17:00:00',
            'late_minutes' => 30, 'worked_hours' => 7.5]);
        $forgot = $this->day('2026-10-09', ['status' => 'present', 'clock_in_at' => '2026-10-09 08:00:00', 'clock_out_at' => '2026-10-09 17:00:00',
            'worked_hours' => 8, 'punches_incomplete' => true]);

        // Sin elegir con / sin goce no se aprueba una falta ni una tardanza
        foreach ([$absentPaid, $latePaid] as $a) {
            try {
                $a->reviewJustification($this->hr, 'approved');
                $this->fail('Debía pedir con o sin goce');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('justification_paid', $e->errors());
            }
        }
        $absentPaid->reviewJustification($this->hr, 'approved', null, true);
        $absentUnpaid->reviewJustification($this->hr, 'approved', null, false);
        $latePaid->refresh()->reviewJustification($this->hr, 'approved', 'Tráfico', true);
        // Marca olvidada: no hay tiempo en juego, no se pide con / sin goce
        $forgot->reviewJustification($this->hr, 'approved');

        $this->assertSame(['excused', true], [$absentPaid->fresh()->status, $absentPaid->fresh()->justification_paid]);
        $this->assertSame(['late', true, 'Tardanza'], [$latePaid->fresh()->status, $latePaid->fresh()->justification_paid, $latePaid->fresh()->incidentLabel()]);
        $this->assertNull($forgot->fresh()->justification_paid);
        $this->assertSame('Marca olvidada', $forgot->fresh()->incidentLabel());
        $this->assertSame('Falta', $absentUnjustified->incidentLabel());

        // Permisos: con / sin goce los elige RR. HH.; vacaciones siempre con goce
        $perm = LeaveRequest::create(['tenant_id' => $this->acme->id, 'user_id' => $this->emp->id, 'type' => 'permission',
            'start_date' => '2026-10-12', 'end_date' => '2026-10-13', 'days' => 2, 'reason' => 'Trámite', 'status' => 'pending']);
        $vac = LeaveRequest::create(['tenant_id' => $this->acme->id, 'user_id' => $this->emp->id, 'type' => 'vacation',
            'start_date' => '2026-10-14', 'end_date' => '2026-10-14', 'days' => 1, 'reason' => 'Viaje', 'status' => 'pending']);
        try {
            $perm->review($this->hr, 'approved');
            $this->fail('Debía pedir con o sin goce');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('with_pay', $e->errors());
        }
        $perm->review($this->hr, 'approved', null, false);
        $vac->review($this->hr, 'approved', null, false); // se ignora: vacaciones siempre con goce
        $this->assertSame([false, true], [$perm->fresh()->with_pay, $vac->fresh()->with_pay]);

        // Planilla: cada cosa en su columna, una sola vez
        $row = app(PayrollExportService::class)->rows(2026, 10)->firstWhere('employee_code', 'E1');
        $this->assertSame(2, $row['days_worked'], 'La tardanza justificada sigue siendo día trabajado');
        $this->assertEqualsWithDelta(15.5, $row['worked_hours'], 0.001, 'Las horas justificadas no se suman como trabajadas');
        $this->assertSame([0, 0], [$row['late_count'], $row['late_minutes']], 'La tardanza justificada no cuenta como tardanza');
        $this->assertSame([30, 0], [$row['justified_minutes_paid'], $row['justified_minutes_unpaid']]);
        $this->assertSame([1, 1, 1], [$row['absences'], $row['excused_paid'], $row['excused_unpaid']]);
        $this->assertEquals([0, 2, 1], [$row['permission_paid_days'], $row['permission_unpaid_days'], $row['vacation_days']]);
        $this->assertEquals(0, $row['unclassified']);

        // Reporte de horas: mismos criterios
        $report = collect((new AttendanceReportService())->forUsers(collect([$this->emp]), new ReportFilters($this->acme->id, '2026-10-05', '2026-10-09')))
            ->firstWhere('user_id', $this->emp->id);
        $s = $report['summary'];
        $this->assertSame([2, 0, 30], [$s['days_worked'], $s['late_minutes'], $s['justified_minutes']]);
        $this->assertSame([1, 2], [$s['absences_unjustified'], $s['absences_justified']]);
        $notes = collect($report['days'])->keyBy('date');
        $this->assertSame('Falta justificada (con goce)', $notes['2026-10-06']['note']);
        $this->assertSame('Falta justificada (sin goce)', $notes['2026-10-07']['note']);
        $this->assertSame('Tardanza justificada (con goce)', $notes['2026-10-08']['note']);
    }

    /** Turno 06:30–14:30, entra 11:14 y sale 17:24 (2:54 extra rechazadas): el caso que reportó el ingeniero el 22/12/2026 */
    public function test_recognized_time_with_pay_adds_to_paid_hours_and_the_rest_stays_as_tardiness(): void
    {
        $shift = Shift::create(['tenant_id' => $this->acme->id, 'name' => 'Mañana', 'start_time' => '06:30', 'end_time' => '14:30',
            'daily_hours' => 8, 'working_days' => [1, 2, 3, 4, 5]]);
        $late = fn (string $date) => $this->day($date, ['shift_id' => $shift->id, 'status' => 'late', 'clock_in_at' => "{$date} 11:14:25",
            'clock_out_at' => "{$date} 17:24:03", 'late_minutes' => 284, 'worked_hours' => 6.15, 'overtime_hours' => 2.9, 'overtime_status' => 'rejected']);
        [$all, $part, $unpaid] = [$late('2026-10-05'), $late('2026-10-06'), $late('2026-10-07')];
        $review = fn (Attendance $a, array $data) => $this->actingAs($this->admin())->post(route('attendance.review', $a->id), $data + ['justification_status' => 'approved']);

        // Ni más que la tardanza, ni cero, ni un texto que no es una hora
        foreach (['4:45', '0:00', '3 horas'] as $bad) {
            $review($all, ['justification_paid' => '1', 'justified_time' => $bad])->assertSessionHasErrors('justified_time');
        }
        $this->get('/approvals?tab=justifications')->assertOk()->assertSee('data-justify-minutes="284"', false);
        $this->get(route('attendance.show', $all->id))->assertOk()->assertSee('value="4:44"', false);

        $review($all, ['justification_paid' => '1', 'justified_time' => '4:44'])->assertSessionHasNoErrors();
        $review($part, ['justification_paid' => '1', 'justified_time' => '2:55'])->assertSessionHasNoErrors();
        $review($unpaid, ['justification_paid' => '0'])->assertSessionHasNoErrors();
        $this->assertSame([null, 175, null], [$all->fresh()->justified_minutes, $part->fresh()->justified_minutes, $unpaid->fresh()->justified_minutes]);
        $this->get('/approvals?tab=justifications&status=approved')->assertOk()->assertSee('Reconocido: 2 h 55 min de 4 h 44 min');
        $log = \App\Modules\Core\Models\AuditLog::withoutGlobalScopes()->where('action', 'attendance.justification_approved')->where('subject_id', $part->id)->sole();
        $this->assertSame(175, $log->meta['context']['justified_minutes']);

        // Reporte y tareo: 3:15 de jornada + 4:44 = 7:59; con 2:55 son 6:10 y quedan 1:49 de tardanza; sin goce no suma
        $report = collect((new AttendanceReportService())->forUsers(collect([$this->emp]), new ReportFilters($this->acme->id, '2026-10-05', '2026-10-07')))->sole();
        $days = collect($report['days'])->keyBy('date')->map(fn ($d) => [$d['payable_minutes'], $d['justified_minutes'], $d['late_minutes'], $d['entry_late_minutes']]);
        $this->assertSame([479, 284, 0, 0], $days['2026-10-05']);
        $this->assertSame([370, 175, 109, 109], $days['2026-10-06']);
        $this->assertSame([195, 284, 0, 0], $days['2026-10-07']);
        $this->assertSame('Tardanza justificada (con goce): 2 h 55 min de 4 h 44 min', collect($report['days'])->firstWhere('date', '2026-10-06')['note']);

        // Planilla cuadra al minuto con el tareo
        $row = app(PayrollExportService::class)->rows(2026, 10)->firstWhere('employee_code', 'E1');
        $this->assertSame([1, 109, 284 + 175, 284], [$row['late_count'], $row['late_minutes'], $row['justified_minutes_paid'], $row['justified_minutes_unpaid']]);
        $this->assertEqualsWithDelta((479 + 370 + 195) / 60, $row['payable_hours'], 0.01);

        // Si compensó hasta completar su jornada, lo justificado no se paga dos veces
        $made = $this->day('2026-10-08', ['shift_id' => $shift->id, 'status' => 'late', 'clock_in_at' => '2026-10-08 07:00:00', 'clock_out_at' => '2026-10-08 15:00:00',
            'late_minutes' => 30, 'worked_hours' => 8, 'justification_status' => 'approved', 'justification_paid' => true]);
        $this->assertSame([30, 0, 8.0], [$made->justifiedMinutes(), $made->paidJustifiedMinutes(), $made->payableHours()]);

        // Salida anticipada además de la tardanza: primero cubre la tardanza
        $both = $this->day('2026-10-09', ['shift_id' => $shift->id, 'status' => 'late', 'clock_in_at' => '2026-10-09 07:00:00', 'clock_out_at' => '2026-10-09 14:00:00',
            'late_minutes' => 30, 'early_exit_minutes' => 30, 'worked_hours' => 7, 'justification_status' => 'approved', 'justification_paid' => true, 'justified_minutes' => 40]);
        $row = app(PayrollExportService::class)->rows(2026, 10)->firstWhere('employee_code', 'E1');
        $this->assertSame([109, 20], [$row['late_minutes'], $row['early_exit_minutes']]);
        $this->assertSame(40, $both->paidJustifiedMinutes());
    }

    private function admin(): User
    {
        return $this->admin ??= $this->makeUser($this->acme, 'company_admin');
    }

    public function test_old_approvals_without_treatment_are_flagged_not_guessed(): void
    {
        // Aprobada antes de este cambio: sin con / sin goce → "sin clasificar" en planilla, no se inventa
        $this->day('2026-10-06', ['status' => 'excused', 'justification_status' => 'approved']);
        LeaveRequest::create(['tenant_id' => $this->acme->id, 'user_id' => $this->emp->id, 'type' => 'permission',
            'start_date' => '2026-10-12', 'end_date' => '2026-10-12', 'days' => 1, 'reason' => 'x', 'status' => 'approved']);

        $row = app(PayrollExportService::class)->rows(2026, 10)->firstWhere('employee_code', 'E1');
        $this->assertSame([0, 0, 0], [$row['absences'], $row['excused_paid'], $row['excused_unpaid']]);
        $this->assertEquals(2, $row['unclassified']);
    }
}
