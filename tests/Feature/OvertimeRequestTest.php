<?php

namespace Tests\Feature;

use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\OvertimeRequest;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\HR\Models\LeaveRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Solicitud de horas extra (informe QA 10/12/2026, casos CP-02 a CP-08): el colaborador la pide con
 * motivo, la jefatura la revisa y la decisión se aplica a las horas marcadas de ese día (una sola
 * decisión por día, se paga lo menor entre lo aprobado y lo marcado).
 */
class OvertimeRequestTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $acme;
    private User $supervisor;
    private User $emp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('public');
        Storage::fake('private');

        $this->acme = $this->makeTenant('acme');
        $this->supervisor = $this->makeUser($this->acme, 'supervisor');
        $branch = $this->makeBranch($this->acme, ['supervisor_id' => $this->supervisor->id]);
        $this->supervisor->branches()->attach($branch->id, ['is_primary' => true, 'assigned_from' => '2020-01-01']);
        $this->emp = $this->makeUser($this->acme, 'employee', ['first_name' => 'Rosa', 'last_name' => 'Quispe']);
        $this->emp->branches()->attach($branch->id, ['is_primary' => true, 'assigned_from' => '2020-01-01']);
        $this->travelTo(Carbon::parse('2026-12-10 21:00:00', 'America/Lima'));
    }

    private function ask(array $data = [], ?User $as = null)
    {
        $response = $this->actingIn($as ?? $this->emp, $this->acme)->postJson('/api/attendance/overtime-requests', $data + [
            'work_date' => '2026-12-10', 'start_time' => '18:00', 'end_time' => '20:00', 'reason' => 'Cierre de inventario mensual',
        ]);
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $response;
    }

    /** Jornada real: entrada 08:00 y $minutes trabajados más el descanso fijo de 45 min (sin turno: 8 h) */
    private function workDay(string $date, int $minutes): Attendance
    {
        $gps = ['latitude' => -12.09418, 'longitude' => -77.03560, 'accuracy_meters' => 12, 'device_id' => 'test-device', 'device_os' => 'android'];
        $this->travelTo(Carbon::parse("{$date} 08:00:00", 'America/Lima'));
        $this->actingIn($this->emp, $this->acme)->post('/api/attendance/clock-in', $gps + ['photo' => UploadedFile::fake()->image('in.jpg')])->assertCreated();
        $this->travel($minutes + 45)->minutes();
        $this->actingIn($this->emp, $this->acme)->post('/api/attendance/clock-out', $gps + ['photo' => UploadedFile::fake()->image('out.jpg')])->assertOk();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return Attendance::withoutGlobalScopes()->where('user_id', $this->emp->id)->latest('id')->firstOrFail();
    }

    public function test_valid_request_is_pending_with_two_hours_and_notifies_the_boss(): void // CP-02
    {
        $this->ask()->assertCreated()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.hours', 2);

        $this->assertSame('overtime.request_submitted', $this->supervisor->notifications()->first()?->data['type']);
        $this->assertDatabaseMissing('leave_requests', ['user_id' => $this->emp->id]); // no se guarda como permiso
        $this->actingIn($this->emp, $this->acme)->getJson('/api/attendance/overtime-requests?month=12&year=2026')
            ->assertOk()->assertJsonPath('data.0.start_time', '18:00')->assertJsonPath('data.0.end_time', '20:00');
    }

    public function test_reason_is_required_with_ten_characters(): void // CP-03, CP-04
    {
        $this->ask(['reason' => ''])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->ask(['reason' => 'Inventario'])->assertCreated(); // 10 exactos
        $this->ask(['reason' => '  corto   ', 'start_time' => '21:00', 'end_time' => '22:00'])->assertUnprocessable()->assertJsonValidationErrors('reason');
    }

    public function test_invalid_and_overlapping_hours_are_rejected(): void // CP-05, CP-06
    {
        $this->ask(['end_time' => '18:00'])->assertUnprocessable()->assertJsonValidationErrors('end_time');
        $this->ask(['end_time' => '17:00'])->assertUnprocessable()->assertJsonValidationErrors('end_time');

        $this->ask()->assertCreated();
        $this->ask(['start_time' => '19:00', 'end_time' => '21:00'])->assertUnprocessable()->assertJsonValidationErrors('start_time');
        $this->ask(['start_time' => '20:00', 'end_time' => '21:00'])->assertCreated(); // contiguo, no se cruza

        LeaveRequest::create(['tenant_id' => $this->acme->id, 'user_id' => $this->emp->id, 'type' => 'permission', 'start_date' => '2026-12-11',
            'end_date' => '2026-12-11', 'start_time' => '15:00', 'end_time' => '17:00', 'days' => 1, 'reason' => 'Trámite', 'status' => 'approved']);
        $this->ask(['work_date' => '2026-12-11', 'start_time' => '16:00', 'end_time' => '18:00'])->assertUnprocessable()->assertJsonValidationErrors('start_time');

        $this->ask(['work_date' => '2026-10-01'])->assertUnprocessable()->assertJsonValidationErrors('work_date');
    }

    public function test_approval_applies_to_marked_hours_and_pays_the_lesser(): void // CP-07
    {
        $day = $this->workDay('2026-12-10', 11 * 60); // 3 h extra marcadas
        $this->travelTo(Carbon::parse('2026-12-10 21:00:00', 'America/Lima'));
        $this->ask()->assertCreated();
        $request = OvertimeRequest::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($this->supervisor)->get(route('approvals.index', ['tab' => 'overtime_requests']))->assertOk()
            ->assertSee('Rosa Quispe')->assertSee('Cierre de inventario mensual');
        $this->actingAs($this->supervisor)->get(route('approvals.index', ['tab' => 'overtime']))->assertOk()
            ->assertSee('Cierre de inventario mensual');

        $this->actingAs($this->supervisor)->post(route('approvals.overtime-requests.review', $request->id), ['decision' => 'approved'])
            ->assertSessionHas('success');

        $day->refresh();
        $this->assertSame(['approved', 2.0, $this->supervisor->id], [$day->overtime_status, (float) $day->overtime_approved_hours, $day->overtime_reviewed_by]);
        $this->assertSame('approved', $request->fresh()->status);
        $this->assertSame(['overtime.approved'], $this->emp->notifications()->pluck('data')->pluck('type')->all(), 'un solo aviso al colaborador');
    }

    public function test_future_request_is_applied_when_the_day_closes(): void
    {
        $this->ask(['work_date' => '2026-12-12', 'end_time' => '23:00'])->assertCreated(); // 5 h pedidas
        $this->actingIn($this->supervisor, $this->acme)->postJson('/api/approvals/overtime-requests/' . OvertimeRequest::withoutGlobalScopes()->value('id') . '/approve')
            ->assertOk();
        $this->assertSame('overtime.request_approved', $this->emp->notifications()->first()->data['type']);

        $day = $this->workDay('2026-12-12', 9 * 60 + 30); // marca 1.5 h extra

        $this->assertSame(['approved', 1.5], [$day->overtime_status, (float) $day->overtime_approved_hours]);
    }

    public function test_rejection_needs_reason_and_pays_nothing(): void // CP-08
    {
        $day = $this->workDay('2026-12-10', 10 * 60);
        $this->travelTo(Carbon::parse('2026-12-10 21:00:00', 'America/Lima'));
        $this->ask()->assertCreated();
        $id = OvertimeRequest::withoutGlobalScopes()->value('id');

        $this->actingIn($this->supervisor, $this->acme)->postJson("/api/approvals/overtime-requests/{$id}/reject")->assertUnprocessable();
        $this->actingIn($this->supervisor, $this->acme)->postJson("/api/approvals/overtime-requests/{$id}/reject", ['notes' => 'No estaba programado'])->assertOk();

        $this->assertSame(['rejected', 0.0], [$day->fresh()->overtime_status, $day->fresh()->payableOvertimeHours()]);
        $this->assertSame('overtime.rejected', $this->emp->notifications()->first()->data['type']);
    }

    public function test_reviewing_the_day_resolves_its_pending_request_and_self_review_is_blocked(): void
    {
        $day = $this->workDay('2026-12-10', 10 * 60);
        $this->travelTo(Carbon::parse('2026-12-10 21:00:00', 'America/Lima'));
        $this->ask()->assertCreated();
        $request = OvertimeRequest::withoutGlobalScopes()->firstOrFail();

        $this->actingIn($this->emp, $this->acme)->postJson("/api/approvals/overtime-requests/{$request->id}/approve")->assertForbidden();

        $this->actingAs($this->supervisor)->post(route('approvals.overtime.review', $day->id), ['decision' => 'approved'])->assertSessionHas('success');
        $this->assertSame(['approved', $this->supervisor->id], [$request->fresh()->status, $request->fresh()->reviewed_by]);

        // Ese día ya está revisado: no se puede pedir más
        $this->ask(['start_time' => '20:00', 'end_time' => '21:00'])->assertUnprocessable()->assertJsonValidationErrors('work_date');
    }

    public function test_employee_cancels_a_pending_request(): void
    {
        $id = $this->ask()->assertCreated()->json('data.id');

        $this->actingIn($this->emp, $this->acme)->postJson("/api/attendance/overtime-requests/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->ask()->assertCreated(); // ya no se cruza
    }
}
