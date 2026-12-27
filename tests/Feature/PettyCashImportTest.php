<?php

namespace Tests\Feature;

use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Services\PettyCashImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Importación de caja chica desde Excel: mismas reglas del registro manual, todo o nada, sin duplicados */
class PettyCashImportTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private function xlsx(array $rows): UploadedFile
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([array_keys(PettyCashImport::COLUMNS), ...$rows]);
        $path = tempnam(sys_get_temp_dir(), 'pc') . '.xlsx';
        (new Xlsx($book))->save($path);

        return new UploadedFile($path, 'caja.xlsx', null, null, true);
    }

    public function test_imports_rows_with_sequential_receipts_and_rejects_bad_or_duplicate_files(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $accountant = $this->makeUser($acme, 'accountant');
        $branch = $this->makeBranch($acme);
        foreach (['ADMINISTRACIÓN' => 'GASTOS ADMINISTRATIVOS', 'VENTAS' => 'GASTO VENTAS'] as $name => $type) {
            \App\Modules\Finance\Models\PettyCashConcept::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => $name, 'expense_type' => $type]);
        }
        Supplier::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'LIBRERÍA SUR SAC', 'ruc' => '20123456789']);
        PettyCashExpense::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'receipt_number' => 7, 'date' => '2026-10-01', 'description' => 'Previo',
            'document_type' => 'BOLETA', 'document_number' => 'B001-1', 'amount' => 10, 'cash_box' => 'CAJA EFECTIVO']);

        $good = [
            ['15/10/2026', 'Boleta', '20123456789', 'Útiles', 'Administración', 'PEN', 45.5, 'B001-000123'],
            [46310, 'FACTURA', 'Taxi Pérez', 'Movilidad', 'Ventas', 'S/', '1,200.00', 'F001-9'], // fecha como número de serie de Excel
            [],
        ];

        // Una fila mala (moneda) o un comprobante repetido: no entra nada y se dice la fila
        $this->actingAs($accountant)->post('/petty-cash/import', ['cash_box' => 'CAJA EFECTIVO', 'branch_id' => $branch->id, 'file' => $this->xlsx([...$good, ['16/10/2026', 'BOLETA', '', 'X', 'Ventas', 'USD', 5, '']])])
            ->assertSessionHasErrors(['file' => 'Fila 5: caja chica es en soles (moneda «USD»).']);
        $this->actingAs($accountant)->post('/petty-cash/import', ['cash_box' => 'CAJA EFECTIVO', 'branch_id' => $branch->id, 'file' => $this->xlsx([...$good, ['16/10/2026', 'BOLETA', '', 'X', 'Ventas', '', 5, 'B001-1']])])
            ->assertSessionHasErrors(['file' => 'Fila 5: el comprobante BOLETA B001-1 ya está registrado.']);
        $this->actingAs($accountant)->post('/petty-cash/import', ['cash_box' => 'CAJA EFECTIVO', 'branch_id' => $branch->id, 'file' => $this->xlsx([['31/02/2026', 'VALE', '', '', '', '', 0, '']])])
            ->assertSessionHasErrors('file');
        $this->assertSame(1, PettyCashExpense::withoutGlobalScopes()->count());

        $this->actingAs($accountant)->post('/petty-cash/import', ['cash_box' => 'CAJA PASAJES', 'branch_id' => $branch->id, 'file' => $this->xlsx($good)])
            ->assertSessionHasNoErrors()->assertSessionHas('success', '2 gastos importados (recibos N.º 8 al 9). Nadie está designado para autorizarlos: asigna un responsable en Autorizar caja chica.');

        $rows = PettyCashExpense::withoutGlobalScopes()->where('receipt_number', '>', 7)->orderBy('receipt_number')->get();
        $this->assertSame(['2026-10-15', 'BOLETA', '20123456789', 'LIBRERÍA SUR SAC', 'ADMINISTRACIÓN', '45.50', 'CAJA PASAJES'],
            [$rows[0]->date->toDateString(), $rows[0]->document_type, $rows[0]->ruc, $rows[0]->beneficiary, $rows[0]->category, $rows[0]->amount, $rows[0]->cash_box]);
        $this->assertSame(['2026-10-15', null, 'Taxi Pérez', '1200.00'], [$rows[1]->date->toDateString(), $rows[1]->ruc, $rows[1]->beneficiary, $rows[1]->amount]);

        // El mismo archivo otra vez: duplicado
        $this->actingAs($accountant)->post('/petty-cash/import', ['cash_box' => 'CAJA PASAJES', 'branch_id' => $branch->id, 'file' => $this->xlsx($good)])->assertSessionHasErrors('file');

        // Importar Archivo (Fcaja_chica): # Registros, Total, Válidos y No válidos antes de procesar; no guarda nada
        $before = PettyCashExpense::withoutGlobalScopes()->count();
        $this->actingAs($accountant)->postJson('/petty-cash/import/preview', ['cash_box' => 'CAJA EFECTIVO', 'branch_id' => $branch->id, 'file' => $this->xlsx([
            ['20/10/2026', 'BOLETA', '', 'Agua', 'Ventas', 'PEN', 8, 'B009-1'], ['21/10/2026', 'BOLETA', '', 'Pan', 'Ventas', 'USD', 5, ''],
        ])])->assertOk()->assertJson(['count' => 2, 'total' => 13, 'valid' => 1, 'invalid' => 1, 'errors' => ['Fila 3: caja chica es en soles (moneda «USD»).'],
            'rows' => [['line' => 2, 'ok' => true, 'amount' => 8], ['line' => 3, 'ok' => false]]]);
        $this->assertSame($before, PettyCashExpense::withoutGlobalScopes()->count());

        // Plantilla y permisos
        $this->actingAs($accountant)->get('/petty-cash/template')->assertOk()->assertDownload('plantilla-caja-chica.xlsx');
        $this->actingAs($this->makeUser($acme, 'logistics'))->post('/petty-cash/import', ['cash_box' => 'CAJA PASAJES', 'branch_id' => $branch->id, 'file' => $this->xlsx($good)])->assertForbidden();
    }

    public function test_imports_the_legacy_caja_chica_template_of_the_desktop_erp(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $accountant = $this->makeUser($acme, 'accountant');
        $branch = $this->makeBranch($acme);
        $ana = $this->makeUser($acme, 'employee', ['first_name' => 'Ana', 'last_name' => 'Ruiz Pérez']);
        $choices = json_encode(['responsibles' => ['ANA' => $ana->id], 'concepts' => ['GAST. COMPROBANTE' => 'OTROS GASTOS', 'MOVILIDAD' => 'GASTOS OPERATIVOS']]);
        // Mismos encabezados que C:\ERP negreiros\CAJA_CHICA.xlsx (datos inventados)
        $book = new Spreadsheet();
        $book->getActiveSheet()->fromArray([
            ['FECHA', 'MEDIO PAGO', 'CLASIFICACION', 'SERIE', 'NRO', 'RUC', 'GLOSA', 'RESPONSABLE', 'NRO RECIBO', 'MONTO'],
            ['13/02/2026', 'EFECTIVO', 'GAST. COMPROBANTE', 'E001', '1010', '10181502261', 'Repuestos placa T6C-831', 'Ana', '0', 450],
            ['13/02/2026', 'EFECTIVO', 'MOVILIDAD', '', '', '', 'Taxi a Trujillo', 'Ana', '7', 25],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'pc') . '.xlsx';
        (new Xlsx($book))->save($path);

        // RUC que no está: se consulta en SUNAT (Migo) y se registra el proveedor en esta empresa (sisgere Fcaja_chica)
        config(['services.migo.token' => 'tok-test', 'services.migo.ruc_url' => 'https://migo.test/ruc']);
        \Illuminate\Support\Facades\Http::fake(['migo.test/*' => \Illuminate\Support\Facades\Http::response(['nombre_o_razon_social' => 'REPUESTOS NORTE EIRL', 'direccion' => 'AV. PERU 12', 'distrito' => 'TRUJILLO'])]);

        $this->actingAs($accountant)->post('/petty-cash/import', ['cash_box' => 'CAJA EFECTIVO', 'branch_id' => $branch->id, 'choices' => $choices, 'file' => new UploadedFile($path, 'CAJA_CHICA.xlsx', null, null, true)])
            ->assertSessionHasNoErrors();
        $rows = PettyCashExpense::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame([['RECIBO', 'E001-1010', 'Repuestos placa T6C-831', 'GAST. COMPROBANTE', '10181502261', 'REPUESTOS NORTE EIRL'], ['SIN COMPROBANTE', null, 'Taxi a Trujillo', 'MOVILIDAD', null, null]],
            $rows->map(fn ($e) => [$e->document_type, $e->document_number, $e->description, $e->category, $e->ruc, $e->beneficiary])->all());
        $supplier = Supplier::withoutGlobalScopes()->where('ruc', '10181502261')->sole();
        $this->assertSame([$acme->id, 'REPUESTOS NORTE EIRL', 'TRUJILLO'], [$supplier->tenant_id, $supplier->name, $supplier->city]);
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    /** Informe de pruebas Esolutionsnet, HAL-05: el Excel de la caja con sus columnas y lo que no se reconoce */
    public function test_the_cash_excel_keeps_agency_method_responsible_and_billed_company(): void
    {
        $this->seedRoles();
        $acme = $this->makeTenant('acme', ['company_name' => 'TURISMO NEGREIROS S.A', 'ruc' => '20111111111']);
        $group = $this->makeTenant('group', ['company_name' => 'GROUP C & P S.A.C.']);
        $accountant = $this->makeUser($acme, 'accountant');
        $trujillo = $this->makeBranch($acme, ['name' => 'AG. TRUJILLO']);
        $foreign = $this->makeBranch($group);
        $karina = $this->makeUser($acme, 'employee', ['first_name' => 'Karina Elizabeth', 'last_name' => 'Negreiros Acevedo']);
        $nelmer = $this->makeUser($acme, 'employee', ['first_name' => 'Nélmer', 'last_name' => 'Rodríguez Paz']);
        $stranger = $this->makeUser($group, 'employee', ['first_name' => 'Edgar', 'last_name' => 'Ajeno']);
        $file = function (array $rows) {
            $book = new Spreadsheet();
            $book->getActiveSheet()->fromArray([['FECHA', 'CLASIFICACION', 'MEDIO PAGO2', 'SERIE', 'NRO', 'RUC', 'GLOSA', 'RESPONSABLE', 'MONTO', 'EMPRESA FACTURADA'], ...$rows]);
            $path = tempnam(sys_get_temp_dir(), 'pc') . '.xlsx';
            (new Xlsx($book))->save($path);

            return new UploadedFile($path, 'caja.xlsx', null, null, true);
        };
        $rows = [
            ['01/08/2026', 'VIATICOS ', 'EFECTIVO', '', '', '', 'Viáticos de ruta', 'KARINA NEGREIROS', 'S/ 195.50', ''],
            ['01/08/2026', 'OTROS GASTOS', 'EFECTIVO', 'F003', '88', '', 'Peaje', 'NELMER RODRIGUES', 20, 'Turismo Negreiros'],
            ['02/08/2026', 'OTROS GASTOS', 'YAPE', '', '', '', 'Estiba', 'JUAN DE LA CALLE', 15, ''],
        ];
        $base = ['cash_box' => 'CAJA EFECTIVO', 'branch_id' => $trujillo->id, 'billed_tenant_id' => $acme->id];
        $preview = fn (array $rows, array $extra = []) => $this->actingAs($accountant)->postJson('/petty-cash/import/preview', $extra + $base + ['file' => $file($rows)]);

        // La agencia es obligatoria y de la empresa; la empresa facturada, una a la que se tiene acceso
        $preview($rows, ['branch_id' => ''])->assertJsonValidationErrors('branch_id');
        $preview($rows, ['branch_id' => $foreign->id])->assertJsonValidationErrors('branch_id');
        $preview($rows, ['billed_tenant_id' => $group->id])->assertJsonValidationErrors('billed_tenant_id');

        // Lo que no se reconoce se avisa por fila antes de guardar; «OTROS GASTOS» ya es un tipo de gasto
        $preview($rows)->assertOk()->assertJson(['count' => 3, 'valid' => 0, 'invalid' => 3,
            'unmatched' => ['responsibles' => ['NELMER RODRIGUES', 'JUAN DE LA CALLE'], 'concepts' => ['VIATICOS']],
            'rows' => [['responsible' => 'Karina Elizabeth Negreiros Acevedo', 'payment_method' => 'EFECTIVO', 'amount' => 195.5,
                'error' => 'Fila 2: elige el tipo de gasto de «VIATICOS».'], ['billed_company' => 'TURISMO NEGREIROS S.A']]]);
        $this->actingAs($accountant)->post('/petty-cash/import', $base + ['file' => $file($rows)])->assertSessionHasErrors('file');
        // Un colaborador de otra empresa no sirve, ni un medio de pago o una empresa que no existen
        $preview($rows, ['choices' => json_encode(['responsibles' => ['NELMER RODRIGUES' => $stranger->id]])])->assertJsonPath('rows.1.ok', false);
        $preview([['01/08/2026', 'OTROS GASTOS', 'PLIN', '', '', '', 'X', '', 5, '']])->assertJsonPath('invalid', 1);
        $preview([['01/08/2026', 'OTROS GASTOS', '', '', '', '', 'X', '', 5, 'GROUP C & P']])->assertJsonPath('errors.0', 'Fila 2: la empresa «GROUP C & P» no está entre tus empresas.');
        $this->assertSame(0, PettyCashExpense::withoutGlobalScopes()->count());

        // Elegido una vez, se importa completo y suma en la agencia
        $choices = json_encode(['responsibles' => ['NELMER RODRIGUES' => $nelmer->id, 'JUAN DE LA CALLE' => 'externo'], 'concepts' => ['VIATICOS' => 'GASTOS OPERATIVOS']]);
        $this->actingAs($accountant)->post('/petty-cash/import', $base + ['choices' => $choices, 'file' => $file($rows)])->assertSessionHasNoErrors();
        $saved = PettyCashExpense::withoutGlobalScopes()->orderBy('id')->get();
        $this->assertSame([
            [$trujillo->id, 'EFECTIVO', 'GASTOS OPERATIVOS', $karina->id, 'KARINA NEGREIROS', $acme->id],
            [$trujillo->id, 'EFECTIVO', 'OTROS GASTOS', $nelmer->id, 'NELMER RODRIGUES', $acme->id],
            [$trujillo->id, 'YAPE', 'OTROS GASTOS', null, 'JUAN DE LA CALLE', $acme->id],
        ], $saved->map(fn ($e) => [$e->branch_id, $e->payment_method, $e->expense_type, $e->responsible_id, $e->responsible_name, $e->billed_tenant_id])->all());

        // La próxima importación ya no pregunta por ellos, y propone la misma agencia
        $preview([['03/08/2026', 'VIATICOS', '', '', '', '', 'Otro', 'NELMER RODRIGUES', 9, '-'], ['03/08/2026', 'VIATICOS', '', '', '', '', 'Otro', 'JUAN DE LA CALLE', 9, '']])
            ->assertJson(['valid' => 2, 'unmatched' => ['responsibles' => [], 'concepts' => []], 'rows' => [['responsible' => 'Nélmer Rodríguez Paz'], ['responsible' => 'JUAN DE LA CALLE']]]);
        $this->actingAs($accountant)->get('/petty-cash?month=2026-08')->assertInertia(fn ($p) => $p->where('import_branch', $trujillo->id)
            ->where('balances', [])->where('pending', 230.5)->where('expenses.data.0.responsible', 'JUAN DE LA CALLE')->where('expenses.data.0.billed_company', 'TURISMO NEGREIROS S.A'));

        // Al editar: el responsable importado conserva su nombre hasta elegir a un colaborador
        $edit = fn (array $extra) => $this->actingAs($accountant)->post("/petty-cash/{$saved[2]->id}", $extra + ['date' => '2026-08-02', 'branch_id' => $trujillo->id, 'cash_box' => 'CAJA EFECTIVO',
            'payment_method' => 'YAPE', 'currency' => 'PEN', 'movement' => 'EGRESO', 'expense_type' => 'OTROS GASTOS', 'category' => 'OTROS GASTOS', 'document_type' => 'SIN COMPROBANTE',
            'description' => 'Estiba', 'amount' => 15, 'billed_tenant_id' => $acme->id])->assertSessionHasNoErrors();
        $edit(['responsible_id' => null]);
        $this->assertSame('JUAN DE LA CALLE', $saved[2]->fresh()->responsible_name);
        $edit(['responsible_id' => $karina->id]);
        $this->assertSame([$karina->id, 'Karina Elizabeth Negreiros Acevedo'], [$saved[2]->fresh()->responsible_id, $saved[2]->fresh()->responsible_name]);
    }
}
