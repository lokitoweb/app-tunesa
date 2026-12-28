<?php

namespace Tests\Feature;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Support\SpreadsheetRows;
use App\Modules\Finance\Models\AssetTransfer;
use App\Modules\Finance\Models\FixedAsset;
use App\Modules\Finance\Models\FixedCost;
use App\Modules\Finance\Models\FuelLoad;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Models\Product;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\StockMovement;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Models\Vehicle;
use App\Modules\Finance\Notifications\AssetTransferNotice;
use App\Modules\Finance\Services\FixedCostImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Informe de pruebas Esolutionsnet, etapa 4: HAL-07 contador de caja chica, HAL-08 costos fijos, HAL-10 gasto por placa y HAL-11 activos por sede */
class AssetsAndVehicleCostsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private function sheet($response): array
    {
        return IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray(null, true, false, false);
    }

    private function file(array $rows): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'cf') . '.xlsx';
        SpreadsheetRows::export($path, 'Costos fijos', array_keys(FixedCostImport::COLUMNS), $rows);

        return new UploadedFile($path, 'costos.xlsx', null, null, true);
    }

    public function test_petty_cash_header_counts_the_filtered_list_and_balances_add_up(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        [$north, $south] = [$this->makeBranch($acme), $this->makeBranch($acme)];
        $row = fn (int $n, array $d) => PettyCashExpense::withoutGlobalScopes()->create($d + ['tenant_id' => $acme->id, 'receipt_number' => $n, 'date' => '2026-08-05', 'description' => 'Gasto',
            'document_type' => 'SIN COMPROBANTE', 'amount' => 10, 'cash_box' => 'CAJA EFECTIVO', 'branch_id' => $north->id, 'movement' => 'EGRESO', 'currency' => 'PEN']);
        $row(1, []);
        $row(2, ['branch_id' => $south->id]);
        $row(3, ['cash_box' => PettyCashExpense::CASH_BOXES[1]]);
        $row(4, ['date' => '2026-07-05']);
        $row(5, ['branch_id' => null]);

        $this->actingAs($this->makeUser($acme, 'accountant'));
        $count = fn (string $q, int $n) => $this->get("/petty-cash?month=2026-08{$q}")->assertInertia(fn ($p) => $p->where('expenses.total', $n)->has('expenses.data', $n));
        $count('', 4);
        $count("&branch={$north->id}", 2);
        $count("&branch={$north->id}&box=" . urlencode(PettyCashExpense::CASH_BOXES[1]), 1);
        // Lo que no tiene agencia se ve aparte: los saldos suman todo lo registrado
        $this->get('/petty-cash?month=2026-08')->assertInertia(fn ($p) => $p->where('balances', fn ($b) => (float) collect($b)->sum('balance') === -50.0 && (float) collect($b)->firstWhere('branch', 'Sin agencia')['balance'] === -10.0));
    }

    public function test_fixed_costs_are_imported_from_the_template_with_their_installments_and_never_twice(): void
    {
        $this->seedRoles();
        [$acme, $other] = [$this->makeTenant('acme'), $this->makeTenant('other')];
        $branch = $this->makeBranch($acme);
        $supervisor = $this->makeUser($acme, 'supervisor');
        $accountant = $this->makeUser($acme, 'accountant');
        DB::table('user_tenant_access')->insert(['user_id' => $accountant->id, 'tenant_id' => $other->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($accountant);

        // La plantilla trae las columnas del informe y su fila de ejemplo no se importa
        $template = $this->sheet($this->get('/fixed-costs/template')->assertDownload());
        $this->assertSame(array_keys(FixedCostImport::COLUMNS), $template[0]);
        $this->post('/fixed-costs/import', ['file' => $this->file([$template[1]])])->assertSessionHasErrors('file');

        $rent = [$acme->company_name, $branch->name, 'Arrendamiento', 'Alquiler Trujillo', 'Inmobiliaria Norte', '20123456789', 1500, 'PEN', 31, '01/01/2027', 12];
        $loan = ['', '', 'PRÉSTAMOS', 'Préstamo bus', 'Banco Uno', '', 'S/ 2,000.50', 'dólares', 5, '20/01/2027', 6];
        $foreign = [$other->company_name] + $rent;

        // Se revisa antes de guardar: totales por año, errores por fila y lo que es de otra empresa
        $preview = $this->postJson('/fixed-costs/import/preview', ['file' => $this->file([$rent, $loan, $foreign])])->assertOk()->json();
        $this->assertSame([2, 2, 0, 1, 18], [$preview['count'], $preview['valid'], $preview['invalid'], $preview['others'], $preview['installments']]);
        $this->assertEquals([['year' => '2027', 'currency' => 'PEN', 'total' => 18000], ['year' => '2027', 'currency' => 'USD', 'total' => 12003]], $preview['totals']);
        $bad = [[2 => 'ALGO'] + $rent, [1 => 'Sede X'] + $rent, [0 => 'Nadie SAC'] + $rent, [6 => -1] + $rent, [9 => '31/02/2027'] + $rent, [10 => 0] + $rent, [5 => '123'] + $rent, $rent, $rent];
        $errors = $this->postJson('/fixed-costs/import/preview', ['file' => $this->file(array_map(function ($r) { ksort($r); return $r; }, $bad))])->assertOk()->json('errors');
        $this->assertCount(8, $errors);
        $this->assertStringContainsString('se repite en la fila 9 en 01/2027', $errors[7]);
        $this->post('/fixed-costs/import', ['file' => $this->file([$loan, [0 => 'Nadie SAC'] + $rent])])->assertSessionHasErrors('file');
        $this->assertSame(0, FixedCost::withoutGlobalScopes()->count(), 'todo o nada');

        $this->post('/fixed-costs/import', ['file' => $this->file([$rent, $loan, $foreign])])->assertSessionHasNoErrors();
        $costs = FixedCost::withoutGlobalScopes()->orderBy('batch')->orderBy('installment')->get()->groupBy('batch')->values();
        $this->assertSame([12, 6], $costs->map->count()->all());
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], $costs[0]->take(4)->map(fn ($c) => $c->date->toDateString())->all(), 'vence el 31 o el último día del mes');
        $this->assertSame('2027-02-05', $costs[1][0]->date->toDateString(), 'el día 5 de enero es anterior al inicio');
        $supplier = Supplier::withoutGlobalScopes()->where('ruc', '20123456789')->sole();
        $this->assertSame([18000.0, $branch->id, $supplier->id, $acme->id, 'USD'], [(float) $costs[0]->sum('amount'), $costs[0][0]->branch_id, $costs[0][0]->supplier_id, $supplier->tenant_id, $costs[1][0]->currency]);

        // Ni el mismo archivo ni un mes que se cruza entran otra vez; anulado, sí
        $this->post('/fixed-costs/import', ['file' => $this->file([$rent])])->assertSessionHasErrors('file');
        $late = [9 => '01/12/2027'] + $rent;
        ksort($late);
        $this->post('/fixed-costs/import', ['file' => $this->file([$late])])->assertSessionHasErrors('file');
        FixedCost::withoutGlobalScopes()->where('batch', 1)->update(['is_active' => false]);
        $this->post('/fixed-costs/import', ['file' => $this->file([$rent])])->assertSessionHasNoErrors();
        $this->get('/fixed-costs?month=2027-03')->assertInertia(fn ($p) => $p->where('totals.all.PEN', 1500)->where('costs.0.branch', null)->where('costs.1.branch', $branch->name));

        $this->actingAs($supervisor)->get('/fixed-costs/template')->assertForbidden();
    }

    public function test_a_vehicle_report_adds_every_module_once(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $branch = $this->makeBranch($acme);
        $user = $this->makeUser($acme, 'accountant');
        $all = ['tenant_id' => $acme->id];
        $supplier = Supplier::withoutGlobalScopes()->create($all + ['name' => 'Grifo Sur', 'ruc' => '20111111111']);
        [$bus, $van] = array_map(fn ($p) => Vehicle::withoutGlobalScopes()->create($all + ['plate' => $p, 'type' => 'BUS']), ['TG-545', 'ABC-123']);
        [$tire, $work] = array_map(fn ($n) => Product::withoutGlobalScopes()->create($all + ['name' => $n, 'unit' => 'UNIDAD (BIENES)']), ['LLANTA', 'ALINEAMIENTO']);
        $order = fn (int $n, array $d) => Requisition::withoutGlobalScopes()->create($d + $all + ['user_id' => $user->id, 'series' => 'TN', 'number' => $n, 'requested_at' => '2026-10-01', 'ordered_at' => '2026-10-10 15:00:00',
            'detail' => 'Orden', 'stage' => 'ordered', 'priority' => 'NORMAL', 'currency' => 'PEN', 'supplier_id' => $supplier->id, 'purchase_order_number' => "OC-{$n}"]);
        $this->actingAs($user);

        // Orden de 4 llantas (800) y servicio (200) para la placa escrita sin guion: las llantas entraron al almacén y salieron 2
        $r = $order(1, ['plate' => 'tg 545', 'amount' => 1000]);
        $r->items()->create(['product_id' => $tire->id, 'kind' => 'product', 'quantity' => 4, 'received_quantity' => 4, 'subtotal' => 800]);
        $r->items()->create(['product_id' => $work->id, 'kind' => 'service', 'quantity' => 1, 'subtotal' => 200]);
        StockMovement::record($all + ['product_id' => $tire->id, 'branch_id' => $branch->id, 'type' => 'in', 'quantity' => 4, 'unit_cost' => 200, 'date' => '2026-10-11', 'requisition_id' => $r->id]);
        StockMovement::record($all + ['product_id' => $tire->id, 'branch_id' => $branch->id, 'type' => 'out', 'quantity' => 2, 'date' => '2026-10-12', 'vehicle_id' => $bus->id, 'destination' => 'operating']);

        // Combustible con su factura: la misma factura en una orden y en caja chica no se suma; de otro emisor sí
        FuelLoad::withoutGlobalScopes()->create($all + ['vehicle_id' => $bus->id, 'date' => '2026-10-31', 'gallons' => 10, 'price_per_gallon' => 15, 'total' => 150, 'odometer' => 1, 'fuel_type' => 'DIESEL', 'supplier_id' => $supplier->id, 'document_number' => 'F001-77']);
        $order(2, ['plate' => 'TG-545', 'amount' => 180, 'invoice_number' => 'F001-00077', 'classification' => 'SUMINISTROS']);
        $cash = fn (int $n, array $d) => PettyCashExpense::withoutGlobalScopes()->create($d + $all + ['receipt_number' => $n, 'date' => '2026-10-15', 'description' => 'Gasto', 'category' => 'FAROS', 'document_type' => 'FACTURA',
            'amount' => 50, 'cash_box' => 'CAJA EFECTIVO', 'branch_id' => $branch->id, 'movement' => 'EGRESO', 'currency' => 'PEN', 'vehicle_id' => $bus->id]);
        $cash(1, ['document_number' => 'f001-77', 'ruc' => '20111111111', 'amount' => 150]);
        $cash(2, ['document_number' => 'F001-77', 'ruc' => '20999999999']);
        // Sin RUC el número no basta para decir que es la misma factura
        $cash(3, ['document_number' => 'F001-77', 'amount' => 60]);
        // No son gasto de esta placa en el mes: por autorizar, ingreso, otra placa, otro mes y orden rechazada
        $cash(4, ['review_status' => 'pending']);
        $cash(5, ['movement' => 'INGRESO']);
        $cash(6, ['vehicle_id' => $van->id, 'amount' => 7]);
        $cash(7, ['date' => '2026-11-01']);
        $order(3, ['plate' => 'TG-545', 'amount' => 999, 'stage' => 'rejected']);

        // 400 llantas + 200 servicio + 150 combustible + 30 que la orden tiene de más + 50 y 60 de caja chica
        $page = $this->get('/finance-reports/vehicles?month=2026-10&plate=TG545')->assertOk()->viewData('page')['props'];
        $this->assertEquals(['PEN' => 890], $page['totals']);
        $this->assertEquals(890, collect($page['lines'])->sum('amount'));
        $this->assertEquals(['LLANTA' => 400, 'ALINEAMIENTO' => 200, 'COMBUSTIBLE' => 150, 'FAROS' => 110, 'SUMINISTROS' => 30], collect($page['concepts'])->pluck('total', 'name')->all());
        $this->assertEquals([800, 150, 150], collect($page['excluded'])->pluck('amount')->sortDesc()->values()->all());
        $this->get('/finance-reports/vehicles?month=2026-10')->assertInertia(fn ($p) => $p->where('by_plate', fn ($b) => collect($b)->pluck('total', 'name')->map(fn ($t) => (float) $t)->all() === ['TG-545' => 890.0, 'ABC-123' => 7.0]));

        // El Excel trae el mismo detalle y total
        $excel = $this->sheet($this->get('/finance-reports/cost_center?from=2026-10-01&to=2026-10-31&plate=TG-545')->assertDownload());
        $this->assertEquals(['TOTAL TG-545', 890], [end($excel)[0], end($excel)[7]]);
        $this->actingAs($this->makeUser($acme, 'supervisor'))->get('/finance-reports/vehicles')->assertForbidden();
    }

    public function test_the_other_screens_follow_the_same_data(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $branch = $this->makeBranch($acme);
        $t = ['tenant_id' => $acme->id];
        $cost = FixedCost::withoutGlobalScopes()->create($t + ['classification' => 'LEASING', 'date' => '2026-03-15', 'amount' => 800, 'currency' => 'PEN', 'batch' => 1, 'installment' => 1, 'is_active' => true, 'branch_id' => $branch->id]);
        FixedCost::withoutGlobalScopes()->create($t + ['classification' => 'LEASING', 'date' => '2026-03-20', 'amount' => 70, 'currency' => 'PEN', 'batch' => 2, 'installment' => 1, 'is_active' => true]);
        $pg = Requisition::withoutGlobalScopes()->create($t + ['series' => 'PG', 'number' => 1, 'requested_at' => now(), 'detail' => 'Leasing', 'stage' => 'ordered', 'currency' => 'PEN', 'classification' => 'GASTOS FIJOS', 'amount' => 800, 'fixed_cost_id' => $cost->id]);
        PaymentInstallment::withoutGlobalScopes()->create($t + ['requisition_id' => $pg->id, 'installment' => 1, 'due_date' => '2026-03-15', 'amount' => 800, 'status' => 'pending']);
        $bus = Vehicle::withoutGlobalScopes()->create($t + ['plate' => 'TG-545', 'type' => 'BUS']);
        foreach ([['EGRESO', 45, 'PEN'], ['INGRESO', 500, 'PEN'], ['EGRESO', 9, 'USD']] as $n => [$movement, $amount, $currency]) {
            PettyCashExpense::withoutGlobalScopes()->create($t + ['receipt_number' => $n + 1, 'date' => '2026-03-02', 'description' => 'x', 'document_type' => 'SIN COMPROBANTE', 'amount' => $amount,
                'cash_box' => 'CAJA EFECTIVO', 'movement' => $movement, 'currency' => $currency, 'vehicle_id' => $bus->id]);
        }

        // Flujo de caja: la cuota enviada a Tesorería cuenta una vez y la reposición de caja no es un gasto
        $this->actingAs($this->makeUser($acme, 'company_admin'));
        $months = fn ($rows) => collect($rows)->mapWithKeys(fn ($r) => [$r['concept'] => $r['months']['2026-03']])->all();
        $this->get('/cash-flow?from=2026-02')->assertInertia(fn ($p) => $p
            ->where('projected', fn ($rows) => $months($rows) == ['Costos fijos · LEASING' => 70, 'Proveedores · GASTOS FIJOS' => 800])
            ->where('actual', fn ($rows) => $months($rows) == ['Caja chica · CAJA EFECTIVO' => 45]));
        $this->get('/cash-flow?from=2026-02&currency=USD')->assertInertia(fn ($p) => $p->where('actual', fn ($rows) => $months($rows) == ['Caja chica · CAJA EFECTIVO' => 9]));

        // Excel: ingresos y egresos no se mezclan, y salen placa y agencia
        $range = '?from=2026-03-01&to=2026-03-31';
        $this->assertCount(4, $this->sheet($this->get("/finance-reports/petty_cash{$range}")));
        $this->assertSame(['EGRESO', 'PEN', 'TG-545'], array_slice($this->sheet($this->get("/finance-reports/petty_cash_detail{$range}"))[1], -3));
        $this->assertSame($branch->name, last($this->sheet($this->get("/finance-reports/fixed_costs{$range}"))[1]));

        // Con gastos o activos no se borran la placa ni la sede
        $this->delete("/vehicles/{$bus->id}")->assertStatus(422);
        FixedAsset::withoutGlobalScopes()->create($t + ['code' => 'AF-1', 'name' => 'Laptop', 'status' => 'active', 'branch_id' => $branch->id]);
        $this->delete("/branches/{$branch->id}")->assertSessionHas('error');
        $this->assertStringContainsString('activo(s) fijo(s)', session('error'));
        $this->assertNull($branch->fresh()->deleted_at);
    }

    public function test_the_plate_of_a_petty_cash_expense_is_saved_and_checked_by_company(): void
    {
        $this->seedRoles();
        [$acme, $other] = [$this->makeTenant('acme'), $this->makeTenant('other')];
        $branch = $this->makeBranch($acme);
        [$mine, $foreign] = array_map(fn ($t) => Vehicle::withoutGlobalScopes()->create(['tenant_id' => $t->id, 'plate' => 'TG-545', 'type' => 'BUS']), [$acme, $other]);
        $data = ['date' => '2026-10-15', 'description' => 'Faros', 'category' => 'FAROS', 'document_type' => 'SIN COMPROBANTE', 'amount' => 50, 'cash_box' => 'CAJA EFECTIVO', 'branch_id' => $branch->id,
            'movement' => 'EGRESO', 'expense_type' => PettyCashExpense::EXPENSE_TYPES[0], 'payment_method' => 'EFECTIVO', 'currency' => 'PEN'];
        $this->actingAs($this->makeUser($acme, 'accountant'));
        $this->post('/petty-cash', $data + ['vehicle_id' => $foreign->id])->assertSessionHasErrors('vehicle_id');
        $this->post('/petty-cash', $data + ['vehicle_id' => $mine->id])->assertSessionHasNoErrors();
        $this->get('/petty-cash?month=2026-10')->assertInertia(fn ($p) => $p->where('expenses.data.0.plate', 'TG-545')->has('vehicles', 1));
    }

    public function test_an_asset_moves_to_the_destination_inventory_only_when_it_is_received(): void
    {
        Notification::fake();
        $this->seedRoles();
        [$acme, $other] = [$this->makeTenant('acme'), $this->makeTenant('other')];
        [$trujillo, $cachicadan] = [$this->makeBranch($acme), $this->makeBranch($acme)];
        $foreign = $this->makeBranch($other);
        [$logistics, $ana, $boss, $outsider] = [$this->makeUser($acme, 'logistics'), $this->makeUser($acme, 'employee'), $this->makeUser($acme, 'supervisor'), $this->makeUser($other, 'logistics')];
        $elsewhere = $this->makeUser($acme, 'supervisor');
        DB::table('branch_supervisors')->insert([['branch_id' => $cachicadan->id, 'user_id' => $boss->id], ['branch_id' => $trujillo->id, 'user_id' => $elsewhere->id]]);
        $data = ['name' => 'CPU Intel Core i5', 'brand' => 'HP', 'serial' => 'S1', 'status' => 'active', 'branch_id' => $trujillo->id, 'employee_id' => $logistics->id];

        $this->actingAs($logistics);
        $this->post('/fixed-assets', [])->assertSessionHasErrors(['name', 'status', 'branch_id', 'employee_id']);
        $this->post('/fixed-assets', ['branch_id' => $foreign->id, 'employee_id' => $outsider->id] + $data)->assertSessionHasErrors(['branch_id', 'employee_id']);
        $this->post('/fixed-assets', $data)->assertSessionHasNoErrors();
        $this->post('/fixed-assets', ['code' => 'inv-7'] + $data)->assertSessionHasNoErrors();
        $this->post('/fixed-assets', ['code' => 'INV-7'] + $data)->assertSessionHasErrors('code');
        $asset = FixedAsset::withoutGlobalScopes()->oldest('id')->first();
        $this->assertStringStartsWith('AF-', $asset->code);

        // La sede no se cambia editando: solo con un traslado
        $this->put("/fixed-assets/{$asset->id}", ['code' => $asset->code, 'branch_id' => $cachicadan->id, 'status' => 'repair'] + $data)->assertSessionHasNoErrors();
        $this->assertSame([$trujillo->id, 'repair'], [$asset->refresh()->branch_id, $asset->status]);

        $move = ['to_branch_id' => $cachicadan->id, 'sent_at' => now(tenant_timezone())->toDateString(), 'employee_id' => $ana->id];
        $this->post("/fixed-assets/{$asset->id}/transfer", ['to_branch_id' => $trujillo->id] + $move)->assertSessionHasErrors('to_branch_id');
        $this->post("/fixed-assets/{$asset->id}/transfer", $move)->assertSessionHasNoErrors();
        $this->post("/fixed-assets/{$asset->id}/transfer", $move)->assertStatus(422); // ya está en camino
        $transfer = AssetTransfer::withoutGlobalScopes()->sole();
        Notification::assertSentTo([$ana, $boss], AssetTransferNotice::class);
        $inventory = fn (Branch $b) => $this->get("/fixed-assets?branch={$b->id}")->assertOk()->viewData('page')['props']['assets']['total'];

        // En camino sigue en origen, y quien lo envió no confirma su propio envío
        $this->assertSame([2, 0], [$inventory($trujillo), $inventory($cachicadan)]);
        $this->post("/fixed-assets/transfers/{$transfer->id}/receive")->assertForbidden();
        $this->actingAs($outsider)->post("/fixed-assets/transfers/{$transfer->id}/receive")->assertNotFound();
        $this->actingAs($elsewhere)->post("/fixed-assets/transfers/{$transfer->id}/receive")->assertForbidden();
        $this->actingAs($ana)->get('/fixed-assets')->assertRedirect(); // un colaborador no entra al panel

        // El supervisor del destino lo ve por confirmar; al recibirlo sale de origen y aparece en destino con su responsable
        $this->actingAs($boss)->get('/fixed-assets')->assertInertia(fn ($p) => $p->has('pending', 1)->where('pending.0.can_receive', true)->where('assets.total', 0)->where('can.manage', false));
        $this->post("/fixed-assets/{$asset->id}/transfer", $move)->assertForbidden();
        $this->post("/fixed-assets/transfers/{$transfer->id}/receive", ['closing_notes' => 'Llegó bien'])->assertSessionHasNoErrors();
        $this->post("/fixed-assets/transfers/{$transfer->id}/receive")->assertStatus(422);
        $this->assertSame([$cachicadan->id, $ana->id], [$asset->refresh()->branch_id, $asset->employee_id]);
        $this->assertSame([0, 1], [$inventory($trujillo), $inventory($cachicadan)]);
        $this->getJson("/fixed-assets/{$asset->id}")->assertOk()->assertJsonPath('transfers.0.status', 'received')->assertJsonPath('transfers.0.from', $trujillo->name)->assertJsonPath('transfers.0.closed_by', $boss->full_name);
        Notification::assertSentTo($logistics, AssetTransferNotice::class);

        // Anulado se queda donde estaba; de baja sale del inventario y no se traslada
        $this->actingAs($logistics)->post("/fixed-assets/{$asset->id}/transfer", ['to_branch_id' => $trujillo->id] + $move)->assertSessionHasNoErrors();
        $this->post('/fixed-assets/transfers/' . AssetTransfer::withoutGlobalScopes()->max('id') . '/cancel')->assertSessionHasNoErrors();
        $this->assertSame($cachicadan->id, $asset->refresh()->branch_id);
        $this->assertSame('CPU Intel Core i5', $this->sheet($this->get("/fixed-assets?branch={$cachicadan->id}&export=1")->assertDownload())[1][1]);
        $this->put("/fixed-assets/{$asset->id}", ['code' => $asset->code, 'status' => 'retired', 'employee_id' => $ana->id] + $data)->assertSessionHasNoErrors();
        $this->assertSame(0, $inventory($cachicadan));
        $this->post("/fixed-assets/{$asset->id}/transfer", ['to_branch_id' => $trujillo->id] + $move)->assertStatus(422);
    }
}
