<?php

namespace Tests\Feature;

use App\Modules\Finance\Models\BankMatch;
use App\Modules\Finance\Models\BankStatementLine;
use App\Modules\Finance\Models\CompanyBankAccount;
use App\Modules\Finance\Models\FixedCost;
use App\Modules\Finance\Models\PaymentCancellation;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Services\BankStatementImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Conciliación bancaria: importar el extracto, cruzar solo lo seguro, conciliar a mano, justificar y liberar */
class BankReconciliationTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private function csv(array $rows): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('extracto.csv', implode("\n", array_map(fn ($r) => implode(';', $r), $rows)));
    }

    private function payment($account, float $amount, string $date, string $operation): PaymentCancellation
    {
        $n = Requisition::withoutGlobalScopes()->count() + 1;
        $r = Requisition::withoutGlobalScopes()->create(['tenant_id' => $account->tenant_id, 'series' => 'RQ', 'number' => $n, 'requested_at' => now(), 'detail' => "Pago {$n}",
            'stage' => 'paid', 'amount' => $amount, 'currency' => 'PEN', 'installments' => 1, 'purchase_order_number' => "OC-{$n}"]);
        $p = PaymentInstallment::withoutGlobalScopes()->create(['tenant_id' => $account->tenant_id, 'requisition_id' => $r->id, 'installment' => 1, 'amount' => $amount, 'status' => 'paid']);

        return PaymentCancellation::withoutGlobalScopes()->create(['tenant_id' => $account->tenant_id, 'payment_installment_id' => $p->id, 'company_bank_account_id' => $account->id,
            'paid_at' => $date, 'amount' => $amount, 'operation_number' => $operation, 'bank' => 'BCP', 'account_number' => '191']);
    }

    public function test_imports_matches_only_what_is_certain_and_protects_the_payment(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $accountant = $this->makeUser($acme, 'accountant');
        $outsider = $this->makeUser($this->makeTenant('other'), 'accountant');
        $account = CompanyBankAccount::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'bank' => 'BCP', 'account_number' => '191', 'currency' => 'PEN', 'is_active' => true]);
        $single = $this->payment($account, 1200.50, '2026-08-03', '00123456');
        $batch = [$this->payment($account, 300, '2026-08-05', '777888'), $this->payment($account, 200, '2026-08-05', '777888')];
        $twins = [$this->payment($account, 80, '2026-08-10', '11111'), $this->payment($account, 80, '2026-08-10', '22222')];
        $fixed = FixedCost::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'period' => '2026-08', 'classification' => 'LEASING', 'date' => '2026-08-15', 'amount' => 950, 'currency' => 'PEN',
            'installment' => 1, 'batch' => 1, 'frequency' => 30, 'is_active' => true, 'paid_at' => '2026-08-15', 'operation_number' => '', 'company_bank_account_id' => $account->id]);
        $yape = PettyCashExpense::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'receipt_number' => 1, 'date' => '2026-08-20', 'description' => 'Peaje', 'amount' => 25, 'cash_box' => 'CAJA EFECTIVO',
            'movement' => 'EGRESO', 'payment_method' => 'YAPE', 'currency' => 'PEN', 'review_status' => 'authorized']);

        // Extracto real: título antes del encabezado, cargo y abono separados, dos comisiones iguales el mismo día y el total al pie
        $file = fn () => $this->csv([
            ['Cuenta 191', '', '', '', ''], ['Fecha de Operación', 'Descripción', 'Nro. de Operación', 'Cargo', 'Abono'],
            ['04/08/2026', 'TRANSF PROVEEDOR', '123456', '1,200.50', ''], ['05/08/2026', 'PLANILLA', '777888', '500.00', ''],
            ['10/08/2026', 'TRANSFERENCIA', '', '80.00', ''], ['16/08/2026', 'LEASING', '', '950.00', ''], ['20/08/2026', 'YAPE', '', '25.00', ''],
            ['31/08/2026', 'ITF', '', '0.10', ''], ['31/08/2026', 'ITF', '', '0.10', ''], ['31/08/2026', 'DEPOSITO CLIENTE', '99', '', '5,000.00'], ['', 'TOTAL', '', '2,755.70', '5,000.00'],
        ]);
        $upload = fn () => $this->actingAs($accountant)->post('/bank-reconciliation/import', ['account' => $account->id, 'file' => $file()]);
        $upload()->assertSessionHasNoErrors();
        $upload()->assertSessionHasNoErrors(); // repetido: nada nuevo
        $this->assertSame(8, BankStatementLine::withoutGlobalScopes()->count());
        $line = fn (string $text) => BankStatementLine::withoutGlobalScopes()->where('description', $text)->first();

        // Por operación (con ceros), una transferencia que pagó a dos, y el único leasing por ese monto; los gemelos no se adivinan
        $this->assertSame(['matched', 'matched', 'matched', 'pending', 'pending'],
            array_map(fn ($t) => $line($t)->status, ['TRANSF PROVEEDOR', 'PLANILLA', 'LEASING', 'TRANSFERENCIA', 'YAPE']));
        $this->assertSame(2, BankMatch::withoutGlobalScopes()->where('bank_statement_line_id', $line('PLANILLA')->id)->count());
        $this->get('/bank-reconciliation?month=2026-08')->assertOk()->assertInertia(fn ($p) => $p->where('summary.matched.debit', 2650.5)->where('unseen.count', 2)->where('unseen.total', 160));

        // Conciliado, el pago no cambia de cuenta ni se borra
        try {
            $single->fresh()->update(['amount' => 1]);
            $this->fail('Debe impedirlo');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        // A mano: la suma debe ser exacta y un pago solo se usa una vez
        $id = $line('TRANSFERENCIA')->id;
        $keys = collect($this->getJson("/bank-reconciliation/lines/{$id}/candidates")->assertOk()->json())->pluck('key');
        $this->assertContains("petty_cash:{$yape->id}", $keys);
        $this->assertNotContains("payment:{$single->id}", $keys);
        $this->post("/bank-reconciliation/lines/{$id}/match", ['payments' => ["payment:{$twins[0]->id}", "payment:{$twins[1]->id}"]])->assertSessionHasErrors('payments');
        $this->post("/bank-reconciliation/lines/{$id}/match", ['payments' => ["payment:{$single->id}"]])->assertSessionHasErrors('payments');
        $this->post("/bank-reconciliation/lines/{$id}/match", ['payments' => ["payment:{$twins[1]->id}"]])->assertSessionHasNoErrors();
        $this->post("/bank-reconciliation/lines/{$line('YAPE')->id}/match", ['payments' => ["petty_cash:{$yape->id}"]])->assertSessionHasNoErrors();

        // Comisiones e ingresos se justifican; liberar devuelve el pago
        $itf = BankStatementLine::withoutGlobalScopes()->where('description', 'ITF')->pluck('id')->all();
        $this->post('/bank-reconciliation/lines/explain', ['ids' => $itf, 'reason' => 'other'])->assertSessionHasErrors('notes');
        $this->post('/bank-reconciliation/lines/explain', ['ids' => $itf, 'reason' => 'commission'])->assertSessionHasNoErrors();
        $this->assertSame('explained', $line('ITF')->status);
        $this->post("/bank-reconciliation/lines/{$line('TRANSF PROVEEDOR')->id}/release")->assertSessionHasNoErrors();
        $single->fresh()->update(['amount' => 1200.50, 'operation_number' => '5']);
        $this->get("/bank-reconciliation/export?account={$account->id}&month=2026-08")->assertOk();

        // Quitar solo borra lo pendiente
        $this->post('/bank-reconciliation/lines/delete', ['ids' => [$line('PLANILLA')->id, $line('DEPOSITO CLIENTE')->id]])->assertSessionHasNoErrors();
        $this->assertNotNull($line('PLANILLA'));
        $this->assertNull($line('DEPOSITO CLIENTE'));

        // Gerencia mira pero no concilia; otra empresa no ve nada
        $manager = $this->makeUser($acme, 'manager');
        $this->actingAs($manager)->get('/bank-reconciliation')->assertOk();
        $this->post("/bank-reconciliation/lines/{$id}/release")->assertForbidden();
        $this->actingAs($outsider)->post("/bank-reconciliation/lines/{$id}/release")->assertNotFound();
    }

    public function test_reads_amounts_as_each_bank_writes_them(): void
    {
        foreach (['S/ -1,200.50' => -1200.5, '(1,200.50)' => -1200.5, '1.200,50' => 1200.5, '1,200.50-' => -1200.5, 'S/. 80' => 80.0, '1,200' => 1200.0, 'abc' => null, '' => null] as $text => $expected) {
            $this->assertSame($expected, BankStatementImport::amount((string) $text), (string) $text);
        }
    }
}
