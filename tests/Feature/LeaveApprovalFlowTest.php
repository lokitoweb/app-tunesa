<?php

namespace Tests\Feature;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\User;
use App\Modules\Core\Presenters\AuditLogPresenter;
use App\Modules\Core\Services\RolePermissions;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Notifications\LeaveRequestReviewed;
use App\Modules\HR\Notifications\LeaveRequestSubmitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * DEF-03: vacaciones pedidas desde la app llegan a "Aprobaciones" del panel de
 * su jefe inmediato (jefe de área) y de RR. HH.; la respuesta avisa al colaborador.
 */
class LeaveApprovalFlowTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_vacation_from_the_app_reaches_area_head_and_hr_and_the_answer_notifies_the_employee(): void
    {
        $this->seedRoles();
        Notification::fake();

        $acme = $this->makeTenant('acme');
        $hr = $this->makeUser($acme, 'hr_manager');
        $head = $this->makeUser($acme, 'supervisor', ['first_name' => 'Rosa', 'last_name' => 'Jefa']);
        $otherSupervisor = $this->makeUser($acme, 'supervisor');
        $sales = Department::create(['tenant_id' => $acme->id, 'name' => 'Ventas', 'head_id' => $head->id, 'is_active' => true]);
        // Sin sede en común con la jefa: la ve por ser jefa de su área
        $emp = $this->makeUser($acme, 'employee', ['department_id' => $sales->id]);

        $created = $this->actingIn($emp, $acme)->postJson('/api/leave-requests', [
            'type' => 'vacation', 'start_date' => '2026-11-02', 'end_date' => '2026-11-06', 'reason' => 'Viaje familiar',
        ])->assertCreated()->assertJsonPath('data.reviewers', 'Rosa Jefa (jefe de área) o RR. HH.');
        $id = $created->json('data.id');

        Notification::assertSentTo([$head, $hr], LeaveRequestSubmitted::class);
        Notification::assertNotSentTo($otherSupervisor, LeaveRequestSubmitted::class);

        // Bandeja web de la jefa: la ve, con quién la revisa
        $this->actingAs($head)->get('/approvals?tab=leave')->assertOk()
            ->assertSee($emp->full_name)->assertSee('Revisa: Rosa Jefa (jefe de área) o RR. HH.');
        $this->actingAs($otherSupervisor)->get('/approvals?tab=leave')->assertOk()->assertDontSee($emp->full_name);
        $this->actingAs($otherSupervisor)->post("/approvals/leave/{$id}", ['decision' => 'approved'])->assertNotFound();

        // También en la app del supervisor (misma regla)
        $this->actingIn($head, $acme)->getJson('/api/approvals/leave-requests')->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($head)->post("/approvals/leave/{$id}", ['decision' => 'approved'])->assertSessionHas('success');
        $this->assertSame('approved', LeaveRequest::find($id)->status);
        Notification::assertSentTo($emp, LeaveRequestReviewed::class);

        // Ya revisada no muestra a quién le toca
        $this->actingIn($emp, $acme)->getJson('/api/leave-requests')->assertJsonPath('data.0.reviewers', null);
    }

    public function test_without_area_head_the_branch_supervisor_or_hr_reviews(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $supervisor = $this->makeUser($acme, 'supervisor', ['first_name' => 'Luis', 'last_name' => 'Sede']);
        $emp = $this->makeUser($acme);
        $branch = $this->makeBranch($acme, ['supervisor_id' => $supervisor->id]);
        $emp->branches()->attach($branch->id, ['is_primary' => true, 'assigned_from' => '2026-01-01']);

        $this->actingIn($emp, $acme)->postJson('/api/leave-requests', [
            'type' => 'permission', 'start_date' => '2026-11-02', 'end_date' => '2026-11-02', 'reason' => 'Trámite',
        ])->assertCreated()->assertJsonPath('data.reviewers', 'Luis Sede (supervisor de sede) o RR. HH.');

        $alone = $this->makeUser($acme);
        $this->actingIn($alone, $acme)->postJson('/api/leave-requests', [
            'type' => 'permission', 'start_date' => '2026-11-03', 'end_date' => '2026-11-03', 'reason' => 'Trámite',
        ])->assertCreated()->assertJsonPath('data.reviewers', 'RR. HH.');
    }

    /** Roles y permisos manda: sin permiso de aprobar no llega el aviso ni se le nombra; si RR. HH. tampoco puede, los administradores */
    public function test_only_who_can_approve_today_is_notified_and_named(): void
    {
        $this->seedRoles();
        Notification::fake();
        $acme = $this->makeTenant('acme');
        $admin = $this->makeUser($acme, 'company_admin');
        $hr = $this->makeUser($acme, 'hr_manager');
        $supervisor = $this->makeUser($acme, 'supervisor', ['first_name' => 'Sandy', 'last_name' => 'Sede']);
        $other = $this->makeTenant('other');
        $guest = $this->makeUser($other, 'supervisor', ['first_name' => 'Karina', 'last_name' => 'Invitada']);
        $guest->extraTenants()->attach($acme->id, ['granted_by' => $admin->id]);
        $branch = $this->makeBranch($acme);
        $branch->syncSupervisors([$supervisor->id, $guest->id]);
        $emp = $this->makeUser($acme);
        $emp->branches()->attach($branch->id, ['is_primary' => true, 'assigned_from' => '2026-01-01']);

        $ask = function (string $day) use ($emp, $acme) {
            Notification::fake();
            User::forgetPermissionMemo();

            return $this->actingIn($emp->fresh(), $acme)->postJson('/api/leave-requests', [
                'type' => 'permission', 'start_date' => $day, 'end_date' => $day, 'reason' => 'Trámite',
            ])->assertCreated()->json('data.reviewers');
        };
        $deny = function (string $role) use ($acme, $admin) {
            $roles = app(RolePermissions::class);
            $roles->save($acme, $role, array_values(array_diff($roles->effective($acme)[$role], ['leave.approve_team', 'leave.approve_all'])), $admin->id);
        };

        // Estándar: igual que siempre
        $this->assertSame('Karina Invitada o Sandy Sede (supervisores de sede) o RR. HH.', $ask('2026-11-02'));
        Notification::assertSentTo([$supervisor, $guest, $hr], LeaveRequestSubmitted::class);
        Notification::assertNotSentTo($admin, LeaveRequestSubmitted::class);

        // La empresa quita aprobar al supervisor: rige aquí también para el invitado de otra empresa
        $deny('supervisor');
        $this->assertSame('RR. HH.', $ask('2026-11-03'));
        Notification::assertSentTo($hr, LeaveRequestSubmitted::class);
        Notification::assertNotSentTo([$supervisor, $guest, $admin], LeaveRequestSubmitted::class);

        // Y a RR. HH.: queda la administración
        $deny('hr_manager');
        $this->assertSame('Administración', $ask('2026-11-04'));
        Notification::assertSentTo($admin, LeaveRequestSubmitted::class);
        Notification::assertNotSentTo([$supervisor, $guest, $hr], LeaveRequestSubmitted::class);

        // El supervisor ya no entra a Aprobaciones pero sigue programando; el administrador sí las ve
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
        $this->actingAs($supervisor->fresh())->get('/approvals')->assertForbidden();
        $this->get('/shifts/schedule')->assertOk();
        $this->actingAs($admin)->get('/approvals')->assertOk()->assertSee('Revisa: Administración');
    }

    public function test_every_review_from_web_or_app_is_in_the_audit_log(): void
    {
        $this->seedRoles();
        Notification::fake();
        $acme = $this->makeTenant('acme');
        $hr = $this->makeUser($acme, 'hr_manager');
        $emp = $this->makeUser($acme);
        [$web, $app] = array_map(fn ($day) => LeaveRequest::create([
            'tenant_id' => $acme->id, 'user_id' => $emp->id, 'type' => 'permission', 'start_date' => $day, 'end_date' => $day,
            'days' => 1, 'reason' => 'Trámite', 'status' => 'pending',
        ]), ['2026-11-02', '2026-11-03']);

        // Sin elegir con / sin goce no se aprueba ni se registra
        $this->actingAs($hr)->post("/approvals/leave/{$web->id}", ['decision' => 'approved'])->assertSessionHasErrors('with_pay');
        $this->assertSame(0, AuditLog::where('subject_type', 'LeaveRequest')->count());

        $this->actingAs($hr)->withHeader('User-Agent', 'PC-RRHH')->post("/approvals/leave/{$web->id}", ['decision' => 'approved', 'with_pay' => '1'])->assertSessionHas('success');
        $log = AuditLog::where('action', 'leave.approved')->where('subject_id', $web->id)->sole();
        $this->assertSame([$hr->id, $acme->id, 'PC-RRHH'], [$log->user_id, $log->tenant_id, $log->user_agent]);
        $this->assertNotNull($log->ip);
        $row = AuditLogPresenter::make($log);
        $this->assertStringContainsString($emp->full_name, $row->subjectLabel());
        // MySQL guarda el JSON con sus claves en otro orden
        $this->assertEquals(['Tipo' => 'Permiso', 'Desde' => '02/11/2026', 'Hasta' => '02/11/2026', 'Días' => '1', 'Con goce de haber' => 'Sí'], $row->contextPairs());

        $this->actingIn($hr, $acme)->postJson("/api/approvals/leave-requests/{$app->id}/reject", ['notes' => 'Falta personal'])->assertOk();
        $this->assertSame($hr->id, AuditLog::where('action', 'leave.rejected')->where('subject_id', $app->id)->sole()->user_id);
    }

    public function test_hr_sets_the_area_head_in_organization(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $admin = $this->makeUser($acme, 'company_admin');
        $head = $this->makeUser($acme, 'supervisor');
        $foreign = $this->makeUser($this->makeTenant('other'), 'supervisor');

        $this->actingAs($admin)->post('/organization/departments', ['name' => 'Caja', 'is_active' => true, 'head_id' => $head->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($head->id, Department::where('name', 'Caja')->value('head_id'));

        // DEF-08: la pantalla muestra quién es el jefe de cada área
        $this->actingAs($admin)->get('/organization')->assertOk()->assertInertia(fn ($page) => $page
            ->where('departments.0.name', 'Caja')->where('departments.0.head', $head->full_name));

        $this->actingAs($admin)->post('/organization/departments', ['name' => 'Almacén', 'is_active' => true, 'head_id' => $foreign->id])
            ->assertSessionHasErrors('head_id');
    }
}
