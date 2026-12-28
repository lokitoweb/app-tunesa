<?php

namespace Tests\Feature;

use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Models\Supplier;
use App\Modules\HR\Models\EmployeeProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\Feature\Concerns\CutsPayroll;
use Tests\TestCase;

/**
 * Informe de pruebas funcionales Esolutionsnet: requerimientos de pago sin productos ni cotización (HAL-01, HAL-04)
 * y cuenta del colaborador aprobada desde Pagos de RRHH (HAL-03).
 */
class PaymentRequisitionTest extends TestCase
{
    use CreatesTenants, CutsPayroll, RefreshDatabase;

    private function payload(array $extra = []): array
    {
        return $extra + ['requested_at' => '2026-12-20', 'detail' => 'Pago recibo de honorarios', 'priority' => 'NORMAL', 'payment_kind' => 'HONORARIOS',
            'agency' => 'AG. TRUJILLO', 'amount' => 450, 'currency' => 'PEN', 'payment_due_date' => '2026-12-30', 'payment_method' => 'TRANSFERENCIA'];
    }

    public function test_a_fee_receipt_needs_no_classification_nor_product_and_goes_straight_to_treasury(): void
    {
        Notification::fake();
        Storage::fake('private');
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $other = $this->makeTenant('other');
        $boss = $this->makeUser($acme, 'supervisor');
        $branch = $this->makeBranch($acme, ['name' => 'AG. TRUJILLO', 'supervisor_id' => $boss->id]);
        $requester = $this->makeUser($acme, 'supervisor');
        $requester->branches()->attach($branch->id, ['is_primary' => true]);
        $manager = $this->makeUser($acme, 'manager');
        Signatory::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'user_id' => $manager->id, 'position' => 'Gerente', 'can_authorize' => true, 'can_approve' => true]);
        $payee = Supplier::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'Asesor Legal', 'ruc' => '10222222222']);
        $foreign = Supplier::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'name' => 'Ajeno', 'ruc' => '10333333333']);
        $send = fn (array $extra = []) => $this->actingAs($requester)->post('/requisitions', $this->payload($extra + ['requester_id' => $requester->id]));

        // Pide a quién, cuánto y cuándo; nunca un proveedor de otra empresa. El Express conserva su tope
        $send(['amount' => '', 'payment_due_date' => ''])->assertSessionHasErrors(['supplier_id', 'amount', 'payment_due_date'])->assertSessionDoesntHaveErrors(['classification', 'items']);
        $send(['supplier_id' => $foreign->id])->assertSessionHasErrors('supplier_id');
        $send(['supplier_id' => $payee->id, 'is_express' => true, 'amount' => 600])->assertSessionHasErrors('amount');
        $send(['supplier_id' => $payee->id, 'payment_kind' => 'OTRA'])->assertSessionHasErrors('payment_kind');
        // Las compras mantienen sus validaciones
        $send(['payment_kind' => null])->assertSessionHasErrors('classification');
        $send(['payment_kind' => null, 'classification' => 'REPUESTOS', 'is_express' => true])->assertSessionHasErrors('items');
        $this->assertSame(0, Requisition::withoutGlobalScopes()->count());

        // Express de honorarios: sin clasificación, producto, vehículo ni kilometraje
        $send(['supplier_id' => $payee->id, 'is_express' => true, 'invoice_number' => 'E001-15', 'invoice_date' => '2026-12-20'])->assertSessionHasNoErrors();
        $r = Requisition::withoutGlobalScopes()->sole();
        $this->assertSame(['HONORARIOS', null, null, $payee->id, $r->code()], [$r->payment_kind, $r->classification, $r->km, $r->supplier_id, $r->orderNumber()]);
        $this->actingAs($requester)->get("/requisitions/{$r->id}/edit")->assertInertia(fn ($p) => $p->where('requisition.payment_kind', 'HONORARIOS')->where('requisition.payment_due_date', '2026-12-30'));
        $this->post("/requisitions/{$r->id}/attachment", ['file' => UploadedFile::fake()->createWithContent('recibo.pdf', "%PDF-1.4\n%%EOF")])->assertSessionHasNoErrors();

        // Sin aprobación: ya está por programar en Tesorería, con el PDF que se adjuntó después; a nadie se le pide aprobarlo
        $this->actingAs($boss)->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertStatus(422);
        Notification::assertNotSentTo([$boss, $manager], \App\Modules\Finance\Notifications\RequisitionPending::class);
        $r->refresh();
        $this->assertSame(['ordered', $r->code(), true], [$r->stage, $r->orderNumber(), Storage::disk('private')->exists((string) $r->invoice_path)]);
        $installment = PaymentInstallment::withoutGlobalScopes()->sole();
        $this->assertSame(['450.00', '2026-12-30', 'pending', null], [$installment->amount, $installment->due_date->toDateString(), $installment->status, $installment->scheduled_for]);
        Notification::assertSentTo($requester, \App\Modules\Finance\Notifications\RequisitionReviewed::class, fn ($n) => $n->requisition->stage === 'ordered' && $n->title() === 'Pago enviado a Tesorería');
        $this->actingAs($this->makeUser($acme, 'accountant'))->get('/treasury')->assertOk()->assertSee($r->code());
        $this->actingAs($requester)->get("/requisitions/{$r->id}")->assertInertia(fn ($p) => $p->where('requisition.payment_kind', 'Recibo por honorarios'));
        $this->get("/requisitions/{$r->id}/order.pdf")->assertOk();
    }

    public function test_hr_registers_insurance_for_payment_and_it_can_turn_into_a_purchase(): void
    {
        Notification::fake();
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $this->makeBranch($acme, ['name' => 'AG. TRUJILLO']);
        $hr = $this->makeUser($acme, 'hr_manager');
        $manager = $this->makeUser($acme, 'manager');
        $insurer = Supplier::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'Aseguradora', 'ruc' => '20444444444']);
        $data = $this->payload(['payment_kind' => 'SEGUROS', 'detail' => 'SCTR enero', 'supplier_id' => $insurer->id, 'amount' => 3200, 'currency' => 'USD', 'requester_id' => $hr->id]);

        $this->actingAs($hr)->get('/requisitions/create?kind=SEGUROS')->assertInertia(fn ($p) => $p->where('requisition.payment_kind', 'SEGUROS'));
        $this->post('/requisitions', $data)->assertSessionHasErrors('exchange_rate');
        $this->post('/requisitions', $data + ['exchange_rate' => 3.75])->assertSessionHasNoErrors();
        $r = Requisition::withoutGlobalScopes()->sole();

        $this->assertSame(['ordered', '3200.00'], [$r->stage, PaymentInstallment::withoutGlobalScopes()->sole()->amount]);

        // Se corrige mientras Tesorería no lo programe: una sola cuota, con lo nuevo
        $this->put("/requisitions/{$r->id}", ['amount' => 3300, 'payment_due_date' => '2026-12-31', 'exchange_rate' => 3.75] + $data)->assertSessionHasNoErrors();
        $installment = PaymentInstallment::withoutGlobalScopes()->sole();
        $this->assertSame(['3300.00', '2026-12-31', '3300.00'], [$installment->amount, $installment->due_date->toDateString(), $r->fresh()->amount_payable]);

        // De pago a compra (esa sí se aprueba) y de vuelta: no arrastra a quién pagar ni deja la cuota
        $this->put("/requisitions/{$r->id}", ['payment_kind' => null, 'classification' => 'SUMINISTROS'] + $data)->assertSessionHasNoErrors();
        $this->assertSame([null, null, null, null, 'requested'], [$r->fresh()->payment_kind, $r->fresh()->supplier_id, $r->fresh()->payment_due_date, $r->fresh()->amount, $r->fresh()->stage]);
        $this->assertSame(0, PaymentInstallment::withoutGlobalScopes()->count());
        Notification::assertSentTo($manager, \App\Modules\Finance\Notifications\RequisitionPending::class);
        $this->put("/requisitions/{$r->id}", $data + ['exchange_rate' => 3.75])->assertSessionHasNoErrors();

        $this->get('/requisitions?kind=payment')->assertInertia(fn ($p) => $p->has('requisitions.data', 1)->where('requisitions.data.0.payment_kind', 'Seguros'));
        $this->get('/requisitions?kind=normal')->assertInertia(fn ($p) => $p->has('requisitions.data', 0));
        // Programado por Tesorería ya no lo toca quien lo registró; sin programar, se anula y no queda por pagar
        $installment = PaymentInstallment::withoutGlobalScopes()->sole();
        $installment->update(['scheduled_for' => '2026-12-30']);
        $this->get("/requisitions/{$r->id}")->assertInertia(fn ($p) => $p->where('can.edit', false)->where('requisition.is_open', false));
        $this->put("/requisitions/{$r->id}", $data + ['exchange_rate' => 3.75])->assertStatus(422);
        $this->post("/requisitions/{$r->id}/cancel")->assertStatus(422);
        $this->assertSame(['3200.00', 0], [$installment->fresh()->amount, $r->quotations()->count()]);
        $installment->update(['scheduled_for' => null]);
        $this->get("/requisitions/{$r->id}")->assertInertia(fn ($p) => $p->where('can.edit', true)->where('requisition.is_open', true));
        $this->post("/requisitions/{$r->id}/cancel")->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 0], [$r->fresh()->stage, PaymentInstallment::withoutGlobalScopes()->count()]);
    }

    public function test_hr_approves_the_account_from_the_payments_grid_and_it_is_not_asked_again(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $hr = $this->makeUser($acme, 'hr_manager');
        $accountant = $this->makeUser($acme, 'accountant');
        $fidel = $this->makeUser($acme, 'employee', ['document_number' => '45871236', 'first_name' => 'Fidel']);
        $gina = $this->makeUser($acme, 'employee', ['document_number' => '45871237', 'first_name' => 'Gina']);
        EmployeeProfile::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'user_id' => $fidel->id, 'bank_name' => 'BCP', 'bank_account_number' => '19145871236', 'payment_info_status' => 'pending']);
        $row = fn ($p, $id) => collect($p)->firstWhere('employee_id', $id);
        $cut = fn (array $rows) => $this->cutSheet($hr, '2026-11', $rows);

        $this->actingAs($hr)->get('/payroll-payments?period=2026-11')->assertInertia(fn ($p) => $p->where('can.verify', true)
            ->where('staff', fn ($s) => $row($s, $fidel->id)['account_status'] === 'pending' && $row($s, $gina->id)['account_status'] === 'none'));
        $cut([['employee_id' => $fidel->id, 'amount' => 100]])->assertSessionHasErrors('rows.0.employee_id');

        // Contabilidad genera pagos pero no aprueba cuentas
        $this->actingAs($accountant)->get('/payroll-payments?period=2026-11')->assertInertia(fn ($p) => $p->where('can.verify', false));
        $this->post("/employees/{$fidel->id}/file/payment-review", ['decision' => 'verified'])->assertForbidden();

        $this->actingAs($hr)->post("/employees/{$fidel->id}/file/payment-review", ['decision' => 'verified'])->assertSessionHasNoErrors();
        $this->get('/payroll-payments?period=2026-11')->assertInertia(fn ($p) => $p
            ->where('staff', fn ($s) => $row($s, $fidel->id)['account_status'] === 'verified' && str_contains($row($s, $fidel->id)['reviewed'], $hr->full_name)));
        $cut([['employee_id' => $fidel->id, 'amount' => 100]])->assertSessionHasNoErrors();

        // Cuenta escrita por RR. HH. en la grilla: vale aunque el legajo no tenga AFP u ONP
        $this->generateSheet($hr, '2026-11')->assertSessionHasNoErrors();
        $cut([['employee_id' => $gina->id, 'amount' => 100, 'bank_name' => 'BCP', 'bank_account_number' => '19145871237']])->assertSessionHasNoErrors();
        $this->generateSheet($hr, '2026-11')->assertSessionHasNoErrors();
        $this->assertSame('verified', EmployeeProfile::withoutGlobalScopes()->where('user_id', $gina->id)->value('payment_info_status'));
        $this->assertSame(2, Requisition::withoutGlobalScopes()->where('payroll_period', '2026-11')->count());
    }
}
