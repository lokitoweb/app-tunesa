<?php

namespace Tests\Feature;

use App\Modules\Finance\Models\PettyCashConcept;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Models\Signatory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Caja chica completa (informe Esolutionsnet 12/12/2026, sección 3): ingresos y egresos por agencia,
 * concepto sin duplicados, sustento obligatorio solo si lo hay, comprobante sin repetir, colaborador
 * o tercero, quién autoriza y saldo por agencia y moneda.
 */
class PettyCashMovementsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_movements_concepts_support_and_balance_per_agency(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $accountant = $this->makeUser($acme, 'accountant');
        $boss = $this->makeUser($acme, 'manager', ['first_name' => 'Rocío', 'last_name' => 'Negreiros']);
        $driver = $this->makeUser($acme, 'employee', ['first_name' => 'Luis', 'last_name' => 'Ramos', 'document_number' => '44556677']);
        Signatory::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'user_id' => $boss->id, 'position' => 'Gerente', 'can_authorize' => true]);
        $keeper = $this->makeUser($acme, 'supervisor');
        $north = $this->makeBranch($acme, ['name' => 'Agencia Norte', 'supervisor_id' => $keeper->id]);
        $south = $this->makeBranch($acme, ['name' => 'Agencia Sur']);
        $base = ['date' => now()->toDateString(), 'branch_id' => $north->id, 'cash_box' => 'CAJA EFECTIVO', 'payment_method' => 'EFECTIVO', 'currency' => 'PEN'];

        // Ingreso (reposición) de 500 en la Norte
        $this->actingAs($accountant)->post('/petty-cash', $base + ['movement' => 'INGRESO', 'expense_type' => 'INGRESO POR VENTAS', 'category' => 'reposicion',
            'document_type' => 'SIN COMPROBANTE', 'description' => 'Reposición de caja', 'amount' => 500])->assertSessionHasNoErrors();

        // Egreso con sustento: exige número; el mismo comprobante del mismo RUC no se repite
        $expense = $base + ['movement' => 'EGRESO', 'expense_type' => 'GASTOS OPERATIVOS', 'category' => '  Repuestos   accesorios ', 'beneficiary_type' => 'TERCERO',
            'document_type' => 'FACTURA', 'ruc' => '20111111111', 'beneficiary' => 'Ferretería Sur', 'description' => 'Pernos', 'amount' => 120, 'authorized_by_id' => $boss->id];
        $this->post('/petty-cash', array_diff_key($expense, ['category' => 1, 'branch_id' => 1]))->assertSessionHasErrors(['category', 'branch_id', 'document_number']);
        $this->post('/petty-cash', array_merge($expense, ['ruc' => '123', 'document_number' => '001-1']))->assertSessionHasErrors('ruc');
        $this->post('/petty-cash', array_merge($expense, ['authorized_by_id' => $driver->id, 'document_number' => '001-1']))->assertSessionHasErrors('authorized_by_id');
        $this->post('/petty-cash', $expense + ['document_number' => '001-545646'])->assertSessionHasNoErrors();
        $this->post('/petty-cash', $expense + ['document_number' => '001-545646'])->assertSessionHasErrors('document_number');

        // Colaborador: se guarda su nombre y su DNI; el concepto se reutiliza sin duplicar
        $this->post('/petty-cash', $base + ['movement' => 'EGRESO', 'expense_type' => 'GASTOS OPERATIVOS', 'category' => 'REPUESTOS ACCESORIOS',
            'beneficiary_type' => 'COLABORADOR', 'employee_id' => $driver->id, 'document_type' => 'SIN COMPROBANTE', 'description' => 'Movilidad', 'amount' => 30])
            ->assertSessionHasNoErrors();
        // En dólares en la Sur
        $this->post('/petty-cash', array_merge($base, ['branch_id' => $south->id, 'currency' => 'USD']) + ['movement' => 'INGRESO', 'expense_type' => 'INGRESO POR VENTAS',
            'category' => 'reposicion', 'document_type' => 'SIN COMPROBANTE', 'description' => 'Apertura', 'amount' => 100])->assertSessionHasNoErrors();

        // Aviso al supervisor de la agencia (informe Esolutionsnet 6); no a quien registró
        \Illuminate\Support\Facades\Notification::assertSentTo($keeper, \App\Modules\Finance\Notifications\PettyCashRegistered::class,
            fn ($n) => $n->title() === 'Egreso de caja chica' && str_contains($n->body(), 'Agencia Norte') && str_contains($n->body(), 'autoriza Rocío Negreiros'));
        \Illuminate\Support\Facades\Notification::assertNotSentTo($accountant, \App\Modules\Finance\Notifications\PettyCashRegistered::class);

        $mobility = PettyCashExpense::withoutGlobalScopes()->where('description', 'Movilidad')->sole();
        $this->assertSame(['Luis Ramos', '44556677', $driver->id], [$mobility->beneficiary, $mobility->ruc, $mobility->employee_id]);
        $this->assertSame(['REPOSICION', 'REPUESTOS ACCESORIOS'], PettyCashConcept::withoutGlobalScopes()->orderBy('name')->pluck('name')->all());

        $this->get('/petty-cash')->assertInertia(fn ($p) => $p
            ->where('total', 150)->where('income', 500)
            ->where('balances', fn ($b) => (float) collect($b)->firstWhere('branch', 'Agencia Norte')['balance'] === 350.0
                && collect($b)->firstWhere('branch', 'Agencia Sur')['currency'] === 'USD')
            ->where('authorizers.0.name', 'Rocío Negreiros')
            ->where('categories', ['REPOSICION', 'REPUESTOS ACCESORIOS']));
    }
}
