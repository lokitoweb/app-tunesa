<?php

namespace Tests\Feature;

use App\Modules\Core\Models\Department;
use App\Modules\Finance\Models\FixedAsset;
use App\Modules\Finance\Models\Product;
use App\Modules\Finance\Models\Quotation;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\StockInvoice;
use App\Modules\Finance\Models\StockMovement;
use App\Modules\Finance\Models\StockUnit;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Informe de pruebas Esolutionsnet, HAL-09 (ingreso por factura y salida con destino) y HAL-12 (detalle progresivo) */
class WarehouseTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private function entry(array $data): array
    {
        return $data + ['with_invoice' => true, 'branch_id' => $this->branch->id, 'date' => '2026-10-20', 'currency' => 'PEN', 'series' => 'f001', 'number' => '00077', 'issued_at' => '2026-10-19'];
    }

    private $branch;

    public function test_an_invoice_adds_stock_once_and_registers_a_new_supplier_and_product(): void
    {
        $this->seedRoles();
        [$acme, $other] = [$this->makeTenant('acme'), $this->makeTenant('other')];
        $this->branch = $this->makeBranch($acme);
        $logistics = $this->makeUser($acme, 'logistics');
        $foreign = Supplier::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'name' => 'Ajeno', 'ruc' => '20999999999']);
        $line = ['product' => 'Laptop', 'quantity' => 2, 'unit_cost' => 1000, 'sku' => 'LT-1', 'brand' => 'HP', 'model' => 'G9', 'serials' => ['aa1', 'AA2']];
        $post = fn (array $d) => $this->actingAs($logistics)->post('/inventory/entries', $this->entry($d));

        // La factura exige proveedor, serie, número y fecha; las series van una por unidad y sin repetir
        $post(['items' => [$line], 'series' => '', 'number' => '', 'issued_at' => ''])->assertSessionHasErrors(['ruc', 'series', 'number', 'issued_at']);
        $post(['items' => [$line], 'supplier_id' => $foreign->id])->assertSessionHasErrors('supplier_id');
        $new = ['ruc' => '20111111111', 'supplier_name' => 'Cómputo SAC'];
        $post($new + ['items' => [['serials' => ['A1']] + $line]])->assertSessionHasErrors('items.0.serials');
        $post($new + ['items' => [['serials' => ['A1', 'a1']] + $line]])->assertSessionHasErrors('items.0.serials');
        $this->assertSame([0, 0, 0], [StockMovement::withoutGlobalScopes()->count(), StockInvoice::withoutGlobalScopes()->count(), Supplier::withoutGlobalScopes()->where('tenant_id', $acme->id)->count()]);

        // En dólares, el stock se valoriza en soles y la factura guarda su total original
        $post($new + ['items' => [$line], 'currency' => 'USD'])->assertSessionHasErrors('exchange_rate');
        $post($new + ['items' => [$line], 'currency' => 'USD', 'exchange_rate' => 3.75])->assertSessionHasNoErrors();
        $invoice = StockInvoice::withoutGlobalScopes()->sole();
        $entry = StockMovement::withoutGlobalScopes()->sole();
        $this->assertSame(['F001-77', '2000.00'], [$invoice->document(), $invoice->total]);
        $this->assertSame(['2.000', '7500.00', 'HP', $invoice->id], [$entry->balance_quantity, $entry->balance_total, $entry->brand, $entry->stock_invoice_id]);
        $this->assertSame(['AA1', 'AA2'], StockUnit::withoutGlobalScopes()->orderBy('id')->pluck('serial')->all());

        // La misma factura no entra dos veces, aunque se escriba distinto; ni una serie que ya está en almacén
        $supplier = Supplier::withoutGlobalScopes()->where('tenant_id', $acme->id)->sole();
        $post(['supplier_id' => $supplier->id, 'series' => 'F001', 'number' => '77', 'items' => [['serials' => []] + $line]])->assertSessionHasErrors('number');
        $post($new + ['number' => '78', 'items' => [['product' => 'LAPTOP', 'quantity' => 1, 'serials' => ['AA2']] + $line]])->assertSessionHasErrors('items.0.serials');
        $post($new + ['number' => '78', 'items' => [['product' => 'LAPTOP', 'quantity' => 1, 'serials' => []] + $line]])->assertSessionHasNoErrors();
        $this->assertSame([1, 1], [Product::withoutGlobalScopes()->count(), Supplier::withoutGlobalScopes()->where('tenant_id', $acme->id)->count()]);

        // Sin factura ni orden es un ajuste y dice por qué
        $post(['with_invoice' => false, 'items' => [$line]])->assertSessionHasErrors('reference');
        $this->actingAs($this->makeUser($acme, 'supervisor'))->post('/inventory/entries', $this->entry($new + ['items' => [$line]]))->assertForbidden();
    }

    public function test_exit_records_who_receives_area_plate_and_destination_and_creates_the_asset(): void
    {
        $this->seedRoles();
        [$acme, $other] = [$this->makeTenant('acme'), $this->makeTenant('other')];
        $this->branch = $this->makeBranch($acme);
        [$logistics, $ana, $outsider, $otherLogistics] = [$this->makeUser($acme, 'logistics'), $this->makeUser($acme, 'employee'), $this->makeUser($other, 'employee'), $this->makeUser($other, 'logistics')];
        $area = Department::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'Operaciones', 'is_active' => true]);
        $vehicle = Vehicle::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'plate' => 'TG-545', 'type' => 'BUS']);
        $this->actingAs($logistics)->post('/inventory/entries', $this->entry(['ruc' => '20111111111', 'supplier_name' => 'Cómputo SAC',
            'items' => [['product' => 'Laptop', 'quantity' => 2, 'unit_cost' => 1000, 'brand' => 'HP', 'model' => 'G9', 'sku' => 'LT-1', 'serials' => ['A1', 'A2']]]]))->assertSessionHasNoErrors();
        $this->post('/inventory/entries', $this->entry(['with_invoice' => false, 'reference' => 'Saldo inicial', 'items' => [['product' => 'Laptop', 'quantity' => 1, 'unit_cost' => 1000]]]))->assertSessionHasNoErrors();
        $product = Product::withoutGlobalScopes()->sole();
        [$u1, $u2] = StockUnit::withoutGlobalScopes()->orderBy('id')->pluck('id')->all();
        $out = fn (array $d) => $this->actingAs($logistics)->post('/inventory/movements', $d + ['product_id' => $product->id, 'branch_id' => $this->branch->id, 'date' => '2026-10-21',
            'quantity' => 1, 'destination' => 'operating', 'employee_id' => $ana->id, 'department_id' => $area->id]);

        $out(['employee_id' => null, 'department_id' => null, 'destination' => null])->assertSessionHasErrors(['employee_id', 'department_id', 'destination']);
        $out(['employee_id' => $outsider->id])->assertSessionHasErrors('employee_id');
        $out(['destination' => 'other'])->assertSessionHasErrors('reference');
        $out(['quantity' => 4])->assertSessionHasErrors('quantity');
        $out(['quantity' => 1.5, 'destination' => 'asset'])->assertSessionHasErrors('quantity');
        // Solo una no tiene serie: para sacar dos hay que decir cuál se va
        $out(['quantity' => 2])->assertSessionHasErrors('unit_ids');
        $out(['unit_ids' => [$u1, $u2]])->assertSessionHasErrors('unit_ids');
        $this->assertSame(2, StockMovement::withoutGlobalScopes()->count());

        // Activo fijo: un registro por unidad, con los datos de su ingreso
        $out(['quantity' => 2, 'unit_ids' => [$u1], 'destination' => 'asset', 'vehicle_id' => $vehicle->id])->assertSessionHasNoErrors();
        $assets = FixedAsset::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame([['A1', 'HP', 'LT-1', '1000.00'], [null, null, null, '1000.00']], $assets->map(fn ($a) => [$a->serial, $a->brand, $a->sku, $a->cost])->all());
        $this->assertSame([$ana->id, $area->id, $vehicle->id], [$assets[0]->employee_id, $assets[0]->department_id, $assets[0]->vehicle_id]);
        $this->assertStringStartsWith('AF-', $assets[0]->code);
        $out(['unit_ids' => [$u1]])->assertSessionHasErrors('unit_ids'); // esa serie ya salió
        $this->getJson("/inventory/units?product={$product->id}&branch={$this->branch->id}")->assertJson(['quantity' => 1, 'units' => [['id' => $u2, 'serial' => 'A2', 'detail' => 'HP · G9 · LT-1']]]);

        // Gasto operativo: descuenta y no crea activo; todo se ve en el kardex
        $out(['unit_ids' => [$u2]])->assertSessionHasNoErrors();
        $this->assertSame(2, FixedAsset::withoutGlobalScopes()->count());
        $this->get("/inventory?product={$product->id}&branch={$this->branch->id}")->assertInertia(fn ($p) => $p->has('kardex', 4)
            ->where('kardex.0.invoice', 'F001-77')->where('kardex.0.supplier', 'Cómputo SAC')->where('kardex.0.serials', ['A1', 'A2'])
            ->where('kardex.2.destination', 'Activo fijo')->where('kardex.2.employee', $ana->full_name)->where('kardex.2.department', 'Operaciones')->where('kardex.2.plate', 'TG-545')
            ->where('kardex.2.assets', $assets->pluck('code')->all())->where('kardex.3.destination', 'Gasto operativo')->where('kardex.3.balance_quantity', 0));
        $this->actingAs($otherLogistics)->getJson("/inventory/units?product={$product->id}&branch={$this->branch->id}")->assertJson(['quantity' => 0, 'units' => []]);
    }

    public function test_a_generic_product_is_specified_in_the_order_and_traced_from_the_warehouse(): void
    {
        Notification::fake();
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $this->branch = $this->makeBranch($acme);
        $logistics = $this->makeUser($acme, 'logistics');
        $supplier = Supplier::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'Llantas Sur', 'ruc' => '20111111111']);
        $generic = Product::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'LLANTA', 'unit' => 'UNIDAD (BIENES)']);
        $r = Requisition::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'user_id' => $logistics->id, 'series' => 'TN', 'number' => 1, 'requested_at' => '2026-10-01',
            'detail' => 'Llantas', 'stage' => 'quoting', 'priority' => 'NORMAL', 'agency' => $this->branch->name]);
        $item = $r->items()->create(['product_id' => $generic->id, 'kind' => 'product', 'quantity' => 4]);
        $quotation = Quotation::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'requisition_id' => $r->id, 'supplier_id' => $supplier->id, 'amount' => 1200, 'currency' => 'PEN',
            'item_prices' => [$item->id => [300, 0]], 'prices_include_igv' => true]);
        $order = ['quotation_id' => $quotation->id, 'type' => 'purchase', 'payment_terms' => 'CONTADO', 'payment_method' => 'TRANSFERENCIA', 'payment_origin' => 'TRANSFERENCIA',
            'priority' => 'NORMAL', 'installments' => 1, 'first_due_date' => now()->toDateString(), 'interval_days' => 30];

        // OC: se completa el detalle; cantidad y precio siguen siendo los cotizados
        $this->actingAs($logistics)->post("/requisitions/{$r->id}/order", $order + ['items' => [['id' => $item->id, 'detail' => str_repeat('X', 98), 'unit_price' => 1]]])->assertSessionHasErrors('items.0.detail');
        $this->assertSame('quoting', $r->fresh()->stage);
        $this->post("/requisitions/{$r->id}/order", $order + ['items' => [['id' => $item->id, 'detail' => 'ARO 15 GOODYEAR', 'unit_price' => 1]]])->assertSessionHasNoErrors();
        $item->refresh();
        $this->assertSame(['LLANTA', 'ARO 15 GOODYEAR'], $item->parts());
        $this->assertSame(['LLANTA ARO 15 GOODYEAR', '300.0000', '4.000'], [$item->product->name, $item->unit_price, $item->quantity]);

        // Pagada al contado antes de llegar: igual se recibe
        $r->fresh()->update(['stage' => 'paid']);
        $this->get("/requisitions/{$r->id}")->assertInertia(fn ($p) => $p->where('can.receive', true));
        $this->get("/inventory?receive={$r->id}")->assertInertia(fn ($p) => $p->has('pending', 1)->where('receiving.items.0.product', 'LLANTA ARO 15 GOODYEAR')
            ->where('receiving.items.0.unit_cost', 300)->where('receiving.branch_id', $this->branch->id));
        // Cotizada sin IGV: el almacén igual la recibe con su IGV
        $r->fresh()->update(['prices_include_igv' => false, 'igv_rate' => 0.18]);
        $this->get("/inventory?receive={$r->id}")->assertInertia(fn ($p) => $p->where('receiving.items.0.unit_cost', 354));
        $r->fresh()->update(['prices_include_igv' => true]);
        $line = fn (float $q) => [['id' => $item->id, 'quantity' => $q, 'unit_cost' => 300, 'sku' => 'GY-15', 'brand' => 'Goodyear', 'model' => 'Aro 15']];
        $receive = fn (float $q, array $d = []) => $this->post('/inventory/entries', $this->entry($d + ['requisition_id' => $r->id, 'items' => $line($q)]));
        $receive(3)->assertSessionHasNoErrors();
        $this->assertSame(['F001-77', null], [$r->fresh()->invoice_number, $r->fresh()->received_at]);

        // Esa factura no puede entrar otra vez sin su orden; en la misma orden sí, hasta lo que falta
        $this->post('/inventory/entries', $this->entry(['supplier_id' => $supplier->id, 'items' => [['product' => 'LLANTA ARO 15 GOODYEAR', 'quantity' => 3, 'unit_cost' => 300]]]))->assertSessionHasErrors('number');
        $receive(2)->assertSessionHasErrors('items.0.quantity');
        $receive(1)->assertSessionHasNoErrors();
        $this->assertNotNull($r->fresh()->received_at);
        $this->assertSame('1200.00', StockInvoice::withoutGlobalScopes()->sole()->total);
        $receive(1)->assertStatus(422);

        // Del kardex a la orden y al requerimiento
        $this->get("/inventory?product={$item->product_id}&branch={$this->branch->id}")->assertInertia(fn ($p) => $p->has('pending', 0)->has('kardex', 2)
            ->where('kardex.0.order', $r->fresh()->purchase_order_number)->where('kardex.0.requisition', $r->fresh()->code())->where('kardex.0.sku', 'GY-15')->where('kardex.1.balance_quantity', 4));
    }
}
