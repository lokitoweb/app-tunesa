<?php

namespace Tests\Feature;

use App\Modules\Core\Models\AuditLog;
use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\RolePermissionOverride;
use App\Modules\Core\Models\User;
use App\Modules\Finance\Models\PayrollSheet;
use App\Modules\Finance\Models\Requisition;
use App\Modules\HR\Models\EmployeeProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\Feature\Concerns\CutsPayroll;
use Tests\TestCase;

/** Informe de pruebas Esolutionsnet, HAL-02: planilla en borrador, cortada y con pagos generados */
class PayrollSheetTest extends TestCase
{
    use CreatesTenants, CutsPayroll, RefreshDatabase;

    private const SAVE = '/payroll-payments/sheets';

    private function paid($tenant, string $dni, bool $verified = true): User
    {
        $user = $this->makeUser($tenant, 'employee', ['document_number' => $dni, 'email' => "e{$dni}@x.test"]);
        EmployeeProfile::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'bank_name' => 'BCP', 'bank_account_number' => "191{$dni}", 'payment_info_status' => $verified ? 'verified' : 'pending']);

        return $user;
    }

    public function test_draft_is_resumed_the_cut_is_closed_and_each_payment_is_generated_once(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $hr = $this->makeUser($acme, 'hr_manager');
        [$ana, $luis, $eva] = [$this->paid($acme, '40000001'), $this->paid($acme, '40000002'), $this->paid($acme, '40000003', false)];
        $rows = fn (array $amounts) => array_map(fn ($id, $a) => ['employee_id' => $id, 'amount' => $a], array_keys($amounts), $amounts);
        $page = fn () => $this->actingAs($hr)->get('/payroll-payments?period=2026-11');
        $amounts = fn ($s) => collect($s)->mapWithKeys(fn ($r) => [$r['employee_id'] => $r['amount'] === null ? null : (float) $r['amount']])->all();

        // Guardar y retomar: los montos (y los ceros) vuelven tal cual; no exige cuentas ni crea pagos
        $this->cutSheet($hr, '2026-11', $rows([$ana->id => 1500.5, $luis->id => 0, $eva->id => 900]), url: self::SAVE)->assertSessionHasNoErrors();
        $page()->assertInertia(fn ($p) => $p->where('draft.version', 1)->where('cuts', [])
            ->where('staff', fn ($s) => $amounts($s) == [$ana->id => 1500.5, $luis->id => 0.0, $eva->id => 900.0]));
        // Quien tenía la pantalla vieja no pisa lo guardado
        $this->post(self::SAVE, ['period' => '2026-11', 'concept' => 'HABERES', 'version' => 0, 'rows' => $rows([$ana->id => 1])])->assertSessionHasErrors('rows');

        // El corte valida solo a quien tiene monto: Eva sin cuenta aprobada lo detiene; sin monto, no
        $this->cutSheet($hr, '2026-11', $rows([$ana->id => 1500.5, $luis->id => 0, $eva->id => 900]))->assertSessionHasErrors('rows.2.employee_id');
        $this->cutSheet($hr, '2026-11', $rows([$ana->id => 0, $eva->id => 0]))->assertSessionHasErrors('rows');
        $this->cutSheet($hr, '2026-11', $rows([$ana->id => 1500.5, $luis->id => 0, $eva->id => 0]))->assertSessionHasNoErrors();
        $page()->assertInertia(fn ($p) => $p->where('cuts.0.status', 'cut')->where('cuts.0.number', 1)->where('cuts.0.total', 1500.5)
            ->where('cuts.0.cut', fn ($c) => str_contains($c, $hr->full_name))
            // Los demás siguen para el siguiente corte, en blanco
            ->where('staff', fn ($s) => $amounts($s) === [$luis->id => null, $eva->id => null] || $amounts($s) === [$eva->id => null, $luis->id => null]));
        // Cerrada: a Ana no se la vuelve a poner ni se cambia su monto
        $this->cutSheet($hr, '2026-11', $rows([$ana->id => 9999]), url: self::SAVE)->assertSessionHasErrors('rows.0.employee_id');

        // Mientras no tenga pagos se reabre con motivo y se junta con el borrador nuevo
        $this->cutSheet($hr, '2026-11', $rows([$luis->id => 700]), url: self::SAVE)->assertSessionHasNoErrors();
        $sheet = $this->sheets($hr, '2026-11', 'HABERES')->where('status', 'cut')->sole();
        $this->post("/payroll-payments/sheets/{$sheet->id}/reopen")->assertSessionHasErrors('reason');
        $this->post("/payroll-payments/sheets/{$sheet->id}/reopen", ['reason' => 'Falta un bono'])->assertSessionHasNoErrors();
        $this->assertSame(1, PayrollSheet::withoutGlobalScopes()->count());
        $this->assertSame('Falta un bono', AuditLog::withoutGlobalScopes()->where('action', 'payroll.sheet_reopened')->sole()->meta['context']['reason']);
        $page()->assertInertia(fn ($p) => $p->where('staff', fn ($s) => $amounts($s)[$ana->id] === 1500.5 && $amounts($s)[$luis->id] === 700.0));

        // Generar: el importe exacto del corte, una sola vez
        $this->cutSheet($hr, '2026-11', $rows([$ana->id => 1600.25, $luis->id => 700]))->assertSessionHasNoErrors();
        // Si entre tanto observan su cuenta, no se genera ninguno
        EmployeeProfile::withoutGlobalScopes()->where('user_id', $luis->id)->update(['payment_info_status' => 'rejected']);
        $this->generateSheet($hr, '2026-11')->assertSessionHasErrors('sheet');
        $this->assertSame(0, Requisition::withoutGlobalScopes()->count());
        EmployeeProfile::withoutGlobalScopes()->where('user_id', $luis->id)->update(['payment_info_status' => 'verified']);
        $this->generateSheet($hr, '2026-11')->assertSessionHasNoErrors();
        $this->post("/payroll-payments/sheets/{$sheet->id}/generate")->assertStatus(422);
        $this->post("/payroll-payments/sheets/{$sheet->id}/reopen", ['reason' => 'tarde'])->assertStatus(422);
        $this->assertSame([[$ana->id, '1600.25'], [$luis->id, '700.00']], Requisition::withoutGlobalScopes()->orderBy('employee_id')->get()->map(fn ($r) => [$r->employee_id, $r->amount])->all());

        // Lo que cambia después va a otro corte y la planilla cerrada queda igual
        EmployeeProfile::withoutGlobalScopes()->where('user_id', $eva->id)->update(['payment_info_status' => 'verified']);
        $this->cutSheet($hr, '2026-11', $rows([$eva->id => 900]))->assertSessionHasNoErrors();
        $page()->assertInertia(fn ($p) => $p->where('cuts.0.status', 'generated')->where('cuts.0.total', 2300.25)->where('cuts.1.number', 2)->where('cuts.1.total', 900));
    }

    public function test_cutting_is_a_separate_permission_per_company_and_other_companies_are_out(): void
    {
        $this->seedRoles();
        [$acme, $other] = [$this->makeTenant('acme'), $this->makeTenant('other')];
        [$hr, $accountant, $otherHr] = [$this->makeUser($acme, 'hr_manager'), $this->makeUser($acme, 'accountant'), $this->makeUser($other, 'hr_manager')];
        $ana = $this->paid($acme, '40000001');
        $rows = [['employee_id' => $ana->id, 'amount' => 100]];

        // El corte es de RR. HH.: Contabilidad prepara, pero no corta (salvo que su empresa se lo active)
        $this->cutSheet($accountant->fresh(), '2026-11', $rows, url: self::SAVE)->assertSessionHasNoErrors();
        $this->cutSheet($accountant->fresh(), '2026-11', $rows)->assertForbidden();
        $this->get('/payroll-payments?period=2026-11')->assertInertia(fn ($p) => $p->where('can.cut', false));

        $this->cutSheet($otherHr, '2026-11', $rows)->assertSessionHasErrors('rows.0.employee_id');
        $this->cutSheet($hr, '2026-11', $rows)->assertSessionHasNoErrors();
        $sheet = $this->sheets($hr, '2026-11', 'HABERES')->sole();
        $this->actingAs($otherHr)->post("/payroll-payments/sheets/{$sheet->id}/generate")->assertNotFound();
        $this->actingAs($accountant->fresh())->post("/payroll-payments/sheets/{$sheet->id}/generate")->assertForbidden();
        $this->post("/payroll-payments/sheets/{$sheet->id}/reopen", ['reason' => 'Falta un bono'])->assertForbidden();
        RolePermissionOverride::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'role' => 'accountant', 'permission_id' => Permission::where('slug', 'payroll.cut')->value('id'), 'granted' => true]);
        $this->app['auth']->forgetGuards();
        \App\Modules\Core\Models\User::forgetPermissionMemo();
        $this->actingAs($accountant->fresh())->post("/payroll-payments/sheets/{$sheet->id}/reopen", ['reason' => 'Falta un bono'])->assertSessionHasNoErrors();
    }
}
