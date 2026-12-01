<?php

namespace Tests\Feature;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RolePermissions;
use App\Modules\HR\Models\EmployeeShift;
use App\Modules\HR\Models\Shift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Pedido de RR. HH. (30/11/2026), todo por Roles y permisos de cada empresa:
 *  - El Excel del Calendario pide «Exportar reportes» (antes bastaba ver la asistencia del equipo).
 *  - «Marcar entrada y salida sin selfie (solo GPS)»: con la selfie obligatoria de la empresa, los roles
 *    con este permiso marcan sin foto; los demás siguen igual.
 */
class MarkWithoutSelfieAndExportPermissionTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $acme;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->withoutPunchTimeLimits();
        Storage::fake('public');
        Storage::fake('private');
        $this->acme   = $this->makeTenant('acme');
        $this->branch = $this->makeBranch($this->acme);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function worker(string $role): User
    {
        $user = $this->makeUser($this->acme, $role, ['hire_date' => '2020-01-01']);
        $user->branches()->attach($this->branch->id, ['is_primary' => true, 'assigned_from' => '2020-01-01']);
        $shift = Shift::create(['tenant_id' => $this->acme->id, 'branch_id' => $this->branch->id, 'name' => 'LV-' . $role, 'type' => 'fixed',
            'start_time' => '08:00', 'end_time' => '17:00', 'grace_period_minutes' => 10, 'working_days' => [1, 2, 3, 4, 5], 'daily_hours' => 8, 'color' => '#3C729E']);
        EmployeeShift::create(['tenant_id' => $this->acme->id, 'user_id' => $user->id, 'shift_id' => $shift->id,
            'branch_id' => $this->branch->id, 'effective_from' => '2020-01-01', 'is_active' => true]);

        return $user;
    }

    /** Entrada sin foto, solo GPS */
    private function clockInWithoutPhoto(User $user)
    {
        $this->travelTo(Carbon::parse('2026-11-02 08:00:00', 'America/Lima'));

        return $this->actingIn($user, $this->acme)->postJson('/api/attendance/clock-in',
            ['latitude' => -12.09418, 'longitude' => -77.03560, 'accuracy_meters' => 12]);
    }

    public function test_calendar_excel_needs_export_permission(): void
    {
        $supervisor = $this->makeUser($this->acme, 'supervisor');
        $hr         = $this->makeUser($this->acme, 'hr_manager');

        // El supervisor ve el calendario de su equipo, pero sin «Exportar reportes» no descarga ni ve el botón
        $this->actingAs($supervisor)->get(route('attendance.calendar'))->assertOk()
            ->assertDontSee(route('attendance.calendar.excel'), false);
        $this->actingAs($supervisor)->get(route('attendance.calendar.excel', ['month' => '2026-11']))->assertForbidden();

        $this->actingAs($hr)->get(route('attendance.calendar'))->assertOk()->assertSee(route('attendance.calendar.excel'), false);
        $this->actingAs($hr)->get(route('attendance.calendar.excel', ['month' => '2026-11']))->assertOk();

        // La empresa se lo da al supervisor en Roles y permisos: ya descarga
        $roles = app(RolePermissions::class);
        $roles->save($this->acme, 'supervisor', array_merge($roles->effective($this->acme)['supervisor'], ['reports.export']), $hr->id);
        $this->actingAs($supervisor->fresh())->get(route('attendance.calendar.excel', ['month' => '2026-11']))->assertOk();
    }

    public function test_selfie_stays_required_for_roles_without_the_permission(): void
    {
        $employee = $this->worker('employee');

        $this->clockInWithoutPhoto($employee)->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->actingIn($employee, $this->acme)->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.permissions.can_mark_without_selfie', false);
    }

    public function test_roles_with_the_permission_clock_in_with_gps_only(): void
    {
        $supervisor = $this->worker('supervisor');

        $this->clockInWithoutPhoto($supervisor)->assertSuccessful();
        $this->actingIn($supervisor, $this->acme)->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('data.permissions.can_mark_without_selfie', true);
        $this->assertNull(\App\Modules\Attendance\Models\Attendance::where('user_id', $supervisor->id)->sole()->clock_in_photo);
    }

    public function test_company_can_remove_the_permission_from_a_role(): void
    {
        $accountant = $this->worker('accountant');
        $roles = app(RolePermissions::class);
        $roles->save($this->acme, 'accountant', array_values(array_diff($roles->effective($this->acme)['accountant'], ['attendance.mark_without_selfie'])), null);

        $this->clockInWithoutPhoto($accountant->fresh())->assertStatus(422)->assertJsonValidationErrors('photo');
    }
}
