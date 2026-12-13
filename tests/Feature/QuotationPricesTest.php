<?php

namespace Tests\Feature;

use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Informe Esolutionsnet 12/12/2026, etapa 1: los precios se registran en la cotización y la OC/OS los
 * hereda sin cambiarlos; en dólares se guarda el tipo de cambio del día.
 */
class QuotationPricesTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private function approvedRequisition(): array
    {
        Storage::fake('private');
        Notification::fake();
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $requester = $this->makeUser($acme, 'supervisor');
        $logistics = $this->makeUser($acme, 'logistics');
        $supplier = Supplier::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'Llantas Sur', 'ruc' => '20111111111']);

        $this->actingAs($requester)->post('/requisitions', [
            'requested_at' => '2026-12-13', 'area' => 'Flota', 'requested_by' => 'Ana', 'detail' => 'Llantas y aceite', 'classification' => 'REPUESTOS', 'priority' => 'ALTO',
            'items' => [['product' => 'Llanta 295', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 4], ['product' => 'Aceite 15W40', 'unit' => 'GALON', 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $r = Requisition::withoutGlobalScopes()->sole();
        $this->actingAs($this->makeUser($acme, 'manager'))->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();

        return [$r, $supplier, $logistics, $acme];
    }

    private function order(Requisition $r, int $quotationId, array $extra = []): array
    {
        return ['quotation_id' => $quotationId, 'type' => 'purchase', 'payment_terms' => 'CREDITO', 'payment_method' => 'TRANSFERENCIA',
            'payment_origin' => 'TRANSFERENCIA', 'priority' => 'ALTO', 'installments' => 1, 'first_due_date' => '2026-12-20', 'interval_days' => 30] + $extra;
    }

    public function test_prices_are_entered_in_the_quotation_and_the_order_inherits_them(): void
    {
        [$r, $supplier, $logistics] = $this->approvedRequisition();
        [$tire, $oil] = $r->items()->orderBy('id')->get()->all();
        $base = ['supplier_id' => $supplier->id, 'currency' => 'PEN', 'quoted_at' => '2026-12-13', 'file' => $this->fakePdf('cot.pdf')];

        // Sin precios no se registra; con uno faltante tampoco
        $this->actingAs($logistics)->post("/requisitions/{$r->id}/quotations", $base)->assertSessionHasErrors('items');
        $this->post("/requisitions/{$r->id}/quotations", $base + ['items' => [['id' => $tire->id, 'unit_price' => 295]]])->assertSessionHasErrors('items');

        $this->post("/requisitions/{$r->id}/quotations", $base + ['prices_include_igv' => true, 'items' => [
            ['id' => $tire->id, 'unit_price' => 295, 'discount_percent' => 0], ['id' => $oil->id, 'unit_price' => 50, 'discount_percent' => 10],
        ]])->assertSessionHasNoErrors();
        $q = $r->quotations()->sole();
        $this->assertSame('1270.00', $q->amount, 'el total sale de los precios (4×295 + 2×50 −10 %)');

        // La orden ignora otros precios y no acepta descuento propio: todo viene de la cotización
        $this->post("/requisitions/{$r->id}/order", $this->order($r, $q->id, ['discount_amount' => 50]))->assertSessionHasErrors('discount_amount');
        $this->post("/requisitions/{$r->id}/order", $this->order($r, $q->id, [
            'prices_include_igv' => false, 'items' => [['id' => $tire->id, 'unit_price' => 1], ['id' => $oil->id, 'unit_price' => 1]],
        ]))->assertSessionHasNoErrors();

        $r->refresh();
        $this->assertSame(['1270.00', '1076.27', '193.73', true], [$r->amount, $r->taxable_amount, $r->igv_amount, $r->prices_include_igv]);
        $this->assertSame(['295.0000', '1180.00'], [$tire->fresh()->unit_price, $tire->fresh()->subtotal]);
        $this->assertSame(['10.00', '90.00'], [$oil->fresh()->discount_percent, $oil->fresh()->subtotal]);
    }

    public function test_dollars_require_the_exchange_rate_and_the_order_keeps_it(): void
    {
        [$r, $supplier, $logistics] = $this->approvedRequisition();
        $quote = $this->pricedItems($r, 400) + ['supplier_id' => $supplier->id, 'currency' => 'USD', 'quoted_at' => '2026-12-13', 'file' => $this->fakePdf('cot.pdf')];

        $this->actingAs($logistics)->post("/requisitions/{$r->id}/quotations", $quote)->assertSessionHasErrors('exchange_rate');
        $this->post("/requisitions/{$r->id}/quotations", $quote + ['exchange_rate' => 3.752])->assertSessionHasNoErrors();
        $q = $r->quotations()->sole();
        $this->assertSame(['USD', '3.7520'], [$q->currency, $q->exchange_rate]);

        $this->post("/requisitions/{$r->id}/order", $this->order($r, $q->id))->assertSessionHasNoErrors();
        $this->assertSame(['USD', '3.7520', '400.00'], [$r->fresh()->currency, $r->fresh()->exchange_rate, $r->fresh()->amount]);
    }

    public function test_direct_payment_in_dollars_requires_the_exchange_rate(): void
    {
        [, $supplier, , $acme] = $this->approvedRequisition();
        $treasurer = $this->makeUser($acme, 'accountant');
        $payload = ['supplier_id' => $supplier->id, 'detail' => 'Repuesto urgente', 'document_type' => 'ORDP', 'document_date' => now()->toDateString(),
            'currency' => 'USD', 'amount' => 150, 'due_date' => now()->toDateString(), 'payment_method' => 'TRANSFERENCIA'];

        $this->actingAs($treasurer)->post('/treasury/direct', $payload)->assertSessionHasErrors('exchange_rate');
        $this->post('/treasury/direct', $payload + ['exchange_rate' => 3.8])->assertSessionHasNoErrors();
        $this->assertSame('3.8000', Requisition::withoutGlobalScopes()->where('is_direct_payment', true)->sole()->exchange_rate);
    }
}
