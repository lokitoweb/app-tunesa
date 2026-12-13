<?php

namespace Tests\Feature;

use App\Modules\Core\Models\User;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\Requisition;
use App\Modules\HR\Models\EmployeeProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Grilla de planilla (informe Esolutionsnet 12/12/2026, sección 4 y ADJ1): personal sin pago con el monto
 * del periodo anterior, edición de banco y cuenta que queda en el legajo, «Generar» todo o nada y
 * «Programar pago» el mismo día solo de los marcados.
 */
class PayrollGridTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private function employee($tenant, string $dni, array $profile = []): User
    {
        $user = $this->makeUser($tenant, 'employee', ['document_number' => $dni, 'email' => "e{$dni}@acme.test"]);
        if ($profile !== []) {
            EmployeeProfile::withoutGlobalScopes()->create(array_merge(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'pension_system' => 'none'], $profile));
        }

        return $user;
    }

    public function test_generate_saves_the_account_in_the_profile_and_schedules_only_the_picked_today(): void
    {
        Notification::fake();
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $hr = $this->makeUser($acme, 'hr_manager');
        $ana = $this->employee($acme, '45871236', ['bank_name' => 'BCP', 'bank_account_number' => '19145871236', 'payment_info_status' => 'verified']);
        $luis = $this->employee($acme, '40000002', ['payment_info_status' => 'incomplete']); // legajo con su pensión, sin cuenta todavía

        // Octubre: Ana cobró 1500 → noviembre lo propone
        $this->actingAs($hr)->post('/payroll-payments/generate', ['period' => '2026-10', 'concept' => 'HABERES', 'rows' => [['employee_id' => $ana->id, 'amount' => 1500]]])
            ->assertSessionHasNoErrors();
        $this->get('/payroll-payments?period=2026-11')->assertInertia(fn ($p) => $p
            ->where('staff', fn ($s) => collect($s)->firstWhere('employee_id', $ana->id)['amount'] == 1500
                && collect($s)->firstWhere('employee_id', $luis->id)['bank'] === null));

        // Luis sin cuenta: nada se guarda (ni la orden de Ana)
        $this->post('/payroll-payments/generate', ['period' => '2026-11', 'concept' => 'HABERES', 'rows' => [
            ['employee_id' => $ana->id, 'amount' => 1600], ['employee_id' => $luis->id, 'amount' => 1200],
        ]])->assertSessionHasErrors('rows.1.employee_id');
        $this->assertSame(0, Requisition::withoutGlobalScopes()->where('payroll_period', '2026-11')->count());

        // Con su banco y cuenta escritos en la grilla: quedan en su legajo verificados por RRHH
        $this->post('/payroll-payments/generate', ['period' => '2026-11', 'concept' => 'HABERES', 'rows' => [
            ['employee_id' => $ana->id, 'amount' => 1600], ['employee_id' => $luis->id, 'amount' => 1200, 'bank_name' => 'Interbank', 'bank_account_number' => '898-3000-1234'],
        ]])->assertSessionHasNoErrors();
        $profile = EmployeeProfile::withoutGlobalScopes()->where('user_id', $luis->id)->sole();
        $this->assertSame(['Interbank', '89830001234', 'verified', $hr->id], [$profile->bank_name, $profile->bank_account_number, $profile->payment_info_status, $profile->payment_verified_by]);
        // No se paga dos veces el mismo periodo
        $this->post('/payroll-payments/generate', ['period' => '2026-11', 'concept' => 'HABERES', 'rows' => [['employee_id' => $ana->id, 'amount' => 1]]])
            ->assertSessionHasErrors('rows.0.employee_id');

        // Programar solo a Luis: hoy, el mismo día
        $luisPay = PaymentInstallment::withoutGlobalScopes()->whereHas('requisition', fn ($q) => $q->withoutGlobalScopes()->where('employee_id', $luis->id))->sole();
        $this->get('/payroll-payments?period=2026-11')->assertInertia(fn ($p) => $p->where('staff', [])->where('payments.1.can_schedule', true));
        $this->post('/payroll-payments/schedule', ['ids' => [$luisPay->id]])->assertSessionHasNoErrors();
        $this->assertSame(now(tenant_timezone())->toDateString(), $luisPay->fresh()->scheduled_for->toDateString());
        $this->post('/payroll-payments/schedule', ['ids' => [$luisPay->id]])->assertStatus(422); // ya programado
        $this->assertSame(1, PaymentInstallment::withoutGlobalScopes()->whereNull('scheduled_for')->whereHas('requisition', fn ($q) => $q->withoutGlobalScopes()->where('payroll_period', '2026-11'))->count());
    }
}
