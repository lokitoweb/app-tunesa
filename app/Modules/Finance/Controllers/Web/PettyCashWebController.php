<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Support\PrivateFile;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\User;
use App\Modules\Finance\Models\PettyCashBatch;
use App\Modules\Finance\Models\PettyCashConcept;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Models\Vehicle;
use App\Modules\Finance\Services\PaymentNotices;
use App\Modules\Finance\Services\PettyCashImport;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use App\Modules\Core\Rules\SafeUpload;

/**
 * Caja chica (Fcaja_chica): ingresos (reposiciones) y egresos por agencia con recibo correlativo y comprobante,
 * y el saldo de cada agencia (informe Esolutionsnet 12/12/2026, sección 3).
 */
class PettyCashWebController extends Controller
{
    private const DISK = TreasuryWebController::VOUCHER_DISK;

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month') : now(tenant_timezone())->format('Y-m');
        $box = in_array($request->query('box'), PettyCashExpense::CASH_BOXES, true) ? $request->query('box') : null;
        $branchId = $request->integer('branch') ?: null;
        $start = Carbon::parse("{$month}-01");

        $query = fn () => PettyCashExpense::whereBetween('date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateTimeString()]) // fin del día: SQLite guarda la fecha con hora
            ->when($box, fn ($q) => $q->where('cash_box', $box))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId));
        $branches = Branch::orderBy('name')->get(['id', 'name']);
        $myBranch = $request->user()->primaryBranch->first()?->id ?? $request->user()->assignedBranch?->id;
        $companies = $this->companies($request);

        return Inertia::render('Finance/Pages/PettyCash/Index', [
            'expenses'   => $query()->with(['vehicle:id,plate', 'branch:id,name', 'responsible:id,first_name,last_name', 'billedTenant:id,company_name', 'creator:id,first_name,last_name', 'authorizer:id,first_name,last_name'])
                ->orderByDesc('date')->orderByDesc('receipt_number')->paginate(50)->withQueryString()
                ->through(fn (PettyCashExpense $e) => [
                    ...$e->only(['id', 'receipt_number', 'description', 'category', 'beneficiary', 'document_type', 'document_number', 'ruc', 'cash_box',
                        'branch_id', 'movement', 'expense_type', 'payment_method', 'beneficiary_type', 'employee_id', 'authorized_by_id', 'currency',
                        'responsible_id', 'responsible_name', 'billed_tenant_id', 'review_status', 'vehicle_id']),
                    'plate' => $e->vehicle?->plate,
                    'responsible' => $e->responsible?->full_name ?? $e->responsible_name, 'billed_company' => $e->billedTenant?->company_name,
                    'branch' => $e->branch?->name, 'created_by_name' => $e->creator?->full_name, 'authorized_by_name' => $e->authorizer?->full_name,
                    'amount' => (float) $e->amount, 'date' => $e->date->toDateString(), 'date_label' => $e->date->format('d/m/Y'),
                    'has_voucher' => (bool) $e->voucher_path,
                ]),
            // Del mes, en soles: los egresos (como antes) y los ingresos aparte
            'total'      => (float) $query()->counted()->where('movement', 'EGRESO')->where('currency', 'PEN')->sum('amount'),
            'income'     => (float) $query()->counted()->where('movement', 'INGRESO')->where('currency', 'PEN')->sum('amount'),
            // Importado que espera a su responsable: se ve, pero no suma
            'pending'    => (float) $query()->where('review_status', 'pending')->sum('amount'),
            'by_box'     => $query()->counted()->where('movement', 'EGRESO')->where('currency', 'PEN')->toBase()->selectRaw('cash_box, sum(amount) as total')->groupBy('cash_box')->pluck('total', 'cash_box'),
            // Saldo de cada agencia y moneda, con todo lo registrado (ingresos − egresos). Lo anterior a que la agencia
            // fuera obligatoria va aparte como «Sin agencia»: así la suma de los saldos cuadra con los movimientos
            'balances'   => PettyCashExpense::counted()->toBase()
                ->selectRaw('branch_id, currency, ' . PettyCashExpense::balanceSql() . ' as balance')->groupBy('branch_id', 'currency')->get()
                ->map(fn ($b) => ['branch' => $b->branch_id ? $branches->firstWhere('id', $b->branch_id)?->name : 'Sin agencia', 'currency' => $b->currency, 'balance' => round((float) $b->balance, 2)])->values(),
            'filters'    => ['month' => $month, 'box' => $box, 'branch' => $branchId],
            'options'    => ['document_types' => PettyCashExpense::DOCUMENT_TYPES, 'cash_boxes' => PettyCashExpense::CASH_BOXES, 'no_support' => PettyCashExpense::NO_SUPPORT,
                'movements' => PettyCashExpense::MOVEMENTS, 'expense_types' => PettyCashExpense::EXPENSE_TYPES, 'payment_methods' => PettyCashExpense::PAYMENT_METHODS,
                'beneficiary_types' => PettyCashExpense::BENEFICIARY_TYPES, 'currencies' => \App\Modules\Finance\Models\Requisition::CURRENCIES],
            'categories' => PettyCashConcept::orderBy('name')->pluck('name'),
            'branches'   => $branches,
            'vehicles'   => Vehicle::orderBy('plate')->get(['id', 'plate']),
            // Agencia por defecto: la del usuario
            'my_branch'  => $myBranch,
            // Agencia propuesta al importar: la del último movimiento registrado; se cambia en la pantalla
            'import_branch' => PettyCashExpense::whereNotNull('branch_id')->latest('id')->value('branch_id') ?? $myBranch,
            // Empresas a cuyo nombre puede estar el comprobante: la actual y las demás a las que tiene acceso
            'companies'  => $companies->map(fn ($t) => ['id' => $t->id, 'name' => $t->company_name])->values(),
            'tenant_id'  => current_tenant_id_or_null(),
            // Área de la importación: define quién la autoriza; se propone la de quien importa
            'departments' => $departments = Department::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'my_department' => $departments->contains('id', $request->user()->department_id) ? $request->user()->department_id : null,
            'employees'  => User::where('status', 'active')->orderBy('first_name')->get(['id', 'first_name', 'last_name', 'document_number'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name, 'document' => $u->document_number]),
            // Quién autoriza: los apoderados con autorización de pagos (Firmas), administrables por empresa
            'authorizers' => Signatory::where('is_active', true)->where('can_authorize', true)->with('user:id,first_name,last_name')->get()
                ->map(fn (Signatory $s) => ['id' => $s->user_id, 'name' => $s->user?->full_name])->filter(fn ($a) => $a['name'])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(current_tenant_id_or_null(), 422, 'Elige una empresa.');
        $data = $this->manual($request);
        $data['voucher_path'] = $request->file('voucher')?->store('finance/' . current_tenant_id_or_null() . '/petty-cash', self::DISK);
        unset($data['voucher']);

        $expense = DB::transaction(fn () => PettyCashExpense::create($data + [
            'receipt_number' => $this->nextReceipt(),
            'created_by'     => $request->user()->id,
        ]));
        $this->audit->log('petty_cash.created', $expense, ['receipt' => $expense->receipt_number, 'amount' => $expense->amount]);
        PaymentNotices::pettyCash($expense, $request->user());

        return back()->with('success', ($expense->movement === 'INGRESO' ? 'Ingreso' : 'Gasto') . " registrado con recibo N.º {$expense->receipt_number}.");
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $expense = PettyCashExpense::findOrFail($id);
        abort_if($expense->review_status === 'rejected', 422, 'Ese movimiento fue rechazado: corrígelo en el Excel y vuelve a importarlo.');
        $data = $this->manual($request, $expense);
        // Lo que el responsable autorizó no cambia de monto, agencia ni caja después
        if ($expense->petty_cash_batch_id && $expense->review_status === 'authorized'
            && (clone $expense)->fill(array_intersect_key($data, array_flip(['amount', 'currency', 'movement', 'branch_id', 'cash_box'])))->isDirty()) {
            throw ValidationException::withMessages(['amount' => 'Este gasto ya fue autorizado: su monto, moneda, movimiento, agencia y caja no se cambian.']);
        }
        if ($request->hasFile('voucher')) {
            if ($expense->voucher_path) {
                Storage::disk(self::DISK)->delete($expense->voucher_path);
            }
            $data['voucher_path'] = $request->file('voucher')->store("finance/{$expense->tenant_id}/petty-cash", self::DISK);
        }
        unset($data['voucher']);
        $expense->update($data);
        $this->audit->log('petty_cash.updated', $expense, ['receipt' => $expense->receipt_number]);

        return back()->with('success', 'Movimiento actualizado.');
    }

    public function destroy(int $id): RedirectResponse
    {
        $expense = PettyCashExpense::findOrFail($id);
        $expense->delete();
        $this->audit->log('petty_cash.deleted', $expense, ['receipt' => $expense->receipt_number, 'amount' => $expense->amount]);

        return back()->with('success', 'Gasto eliminado.');
    }

    public function voucher(int $id)
    {
        $expense = PettyCashExpense::findOrFail($id);

        return PrivateFile::response(self::DISK, $expense->voucher_path);
    }

    /**
     * Importa gastos desde Excel/CSV (columnas del ERP de escritorio). Todo o nada: si una
     * fila no pasa las mismas reglas del registro manual, o el comprobante ya está
     * registrado, no se guarda ninguna y se indica la fila.
     */
    public function import(Request $request): RedirectResponse
    {
        [$rows, $invalid] = $this->checked($request);
        if ($invalid) {
            // Inertia envía un mensaje por campo; se listan las primeras 20 filas con error
            throw ValidationException::withMessages(['file' => implode("\n", array_slice($invalid, 0, 20))]);
        }

        // sisgere Fcaja_chica: un RUC que no está se consulta en SUNAT (Migo) y se registra como proveedor
        $found = $this->suppliersFromSunat(array_unique(array_filter(array_map(fn ($r) => $r['ruc'] && ! $r['beneficiary'] ? $r['ruc'] : null, $rows))));

        [$first, $last, $batch] = DB::transaction(function () use ($rows, $request, $found) {
            $next = $this->nextReceipt();
            $first = $next;
            $batch = PettyCashBatch::create(['department_id' => $request->integer('department_id') ?: null, 'branch_id' => $request->integer('branch_id'), 'cash_box' => $request->input('cash_box'),
                'file_name' => Str::limit($request->file('file')->getClientOriginalName(), 150, ''), 'created_by' => $request->user()->id]);
            foreach ($found as $ruc => $data) {
                $found[$ruc] = Supplier::withTrashed()->where('ruc', $ruc)->value('name')
                    ?? Supplier::create(['ruc' => $ruc, 'name' => $data['name'], 'address' => mb_substr($data['address'], 0, 100) ?: null,
                        'city' => $data['city'] ? mb_substr($data['city'], 0, 50) : null, 'is_active' => true])->name;
            }
            foreach ($rows as $row) {
                $row['beneficiary'] ??= isset($found[$row['ruc']]) ? Str::limit($found[$row['ruc']], 150, '') : null;
                $row['category'] = PettyCashConcept::remember($row['category'], $row['expense_type']);
                PettyCashExpense::create($row + ['receipt_number' => $next++, 'created_by' => $request->user()->id, 'petty_cash_batch_id' => $batch->id, 'review_status' => 'pending']);
            }

            return [$first, $next - 1, $batch->refresh()];
        });
        $this->audit->log('petty_cash.imported', $batch, ['rows' => count($rows), 'receipts' => "{$first}-{$last}", 'cash_box' => $request->input('cash_box')]);

        PaymentNotices::pettyCashBatch($batch, $request->user());
        $people = PettyCashBatch::approversFor($batch->department_id)->pluck('full_name')->implode(', ');

        return back()->with('success', count($rows) . " gastos importados (recibos N.º {$first} al {$last}). " . ($people
            ? "Suman al saldo cuando los autorice {$people}."
            : 'Nadie está designado para autorizarlos: asigna un responsable en Autorizar caja chica.'));
    }

    /**
     * Fcaja_chica › Importar Archivo: la lista antes de procesar, con # Registros, Total, Válidos y No válidos.
     * El .NET contaba válidos y no válidos recién al procesar; aquí se ven antes y no se guarda nada.
     */
    public function preview(Request $request): JsonResponse
    {
        [$rows, $invalid, $unmatched] = $this->checked($request);
        $companies = $this->companies($request)->pluck('company_name', 'id');
        $people = User::whereIn('id', array_filter(array_column($rows, 'responsible_id')))->get(['id', 'first_name', 'last_name'])->pluck('full_name', 'id');

        $plates = Vehicle::whereIn('id', array_filter(array_column($rows, 'vehicle_id')))->pluck('plate', 'id');

        return response()->json([
            // Nombres y conceptos que el sistema no reconoce: se eligen en la pantalla una sola vez
            'unmatched' => $unmatched,
            'count'   => count($rows),
            'total'   => round(array_sum(array_map(fn ($r) => is_numeric($r['amount']) ? (float) $r['amount'] : 0, $rows)), 2),
            'valid'   => count($rows) - count($invalid),
            'invalid' => count($invalid),
            'errors'  => array_values(array_slice($invalid, 0, 50)),
            'rows'    => array_map(fn ($line, $r) => [
                'plate' => $plates[$r['vehicle_id']] ?? null,
                'line' => $line, 'date' => $r['date'], 'document' => trim("{$r['document_type']} {$r['document_number']}"), 'ruc' => $r['ruc'],
                'payment_method' => $r['payment_method'], 'expense_type' => $r['expense_type'], 'error' => $invalid[$line] ?? null,
                'responsible' => $people[$r['responsible_id']] ?? $r['responsible_name'], 'billed_company' => $companies[$r['billed_tenant_id']] ?? null,
                'beneficiary' => $r['beneficiary'], 'description' => $r['description'], 'category' => $r['category'],
                'amount' => is_numeric($r['amount']) ? round((float) $r['amount'], 2) : null, 'ok' => ! isset($invalid[$line]),
            ], array_keys(array_slice($rows, 0, 200, true)), array_slice($rows, 0, 200, true)),
        ]);
    }

    /**
     * Lee el archivo y revisa cada fila con las mismas reglas del registro manual y sin comprobantes repetidos.
     *
     * @return array{0: array<int, array>, 1: array<int, string>, 2: array{responsibles: list<string>, concepts: list<string>}} filas por N.º de fila del Excel, error por fila y lo que hay que elegir a mano
     */
    private function checked(Request $request): array
    {
        abort_unless(current_tenant_id_or_null(), 422, 'Elige una empresa.');
        $companies = $this->companies($request);
        $request->validate([
            'file'     => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
            'cash_box' => ['required', Rule::in(PettyCashExpense::CASH_BOXES)],
            'branch_id' => ['required', Rule::exists('branches', 'id')->where('tenant_id', current_tenant_id_or_null())],
            'billed_tenant_id' => ['nullable', Rule::in($companies->pluck('id')->all())],
            'department_id' => [Rule::requiredIf(fn () => Department::where('is_active', true)->exists()), 'nullable', Rule::exists('departments', 'id')->where('tenant_id', current_tenant_id_or_null())],
            // Lo elegido en la revisión: {"responsibles": {nombre: id | "externo"}, "concepts": {concepto: tipo de gasto}}
            'choices'  => ['nullable', 'json', 'max:60000'],
        ], ['file.mimes' => 'Sube la plantilla en Excel (.xlsx, .xls) o CSV.'], ['file' => 'el archivo', 'cash_box' => 'la caja', 'branch_id' => 'la agencia', 'billed_tenant_id' => 'la empresa facturada', 'department_id' => 'el área']);

        try {
            $rows = PettyCashImport::rows($request->file('file')->getRealPath());
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'No se pudo leer el archivo. Usa la plantilla.']);
        }
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'El archivo no tiene gastos.']);
        }
        if (count($rows) > PettyCashImport::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'Máximo ' . PettyCashImport::MAX_ROWS . ' filas por archivo.']);
        }

        [$rules, $messages, $attributes] = self::rules();
        unset($rules['voucher']);
        $rules['category'] = ['required', 'string', 'max:100'];
        $rules['payment_method'] = ['required', Rule::in(PettyCashExpense::PAYMENT_METHODS)];
        $rules['expense_type'] = ['nullable', Rule::in(PettyCashExpense::EXPENSE_TYPES)];
        $messages['payment_method.in'] = 'El medio de pago no es ' . implode(', ', PettyCashExpense::PAYMENT_METHODS) . '.';
        $messages['expense_type.in'] = 'El tipo de gasto no está en la lista.';
        $attributes['category'] = 'la clasificación';
        [$rows, $pending, $unmatched] = $this->resolve($rows, $request, $companies);
        $errors = [];
        $key = fn ($r) => Str::upper("{$r['document_type']}|{$r['document_number']}|{$r['ruc']}");
        // Comprobantes ya registrados en la empresa, en una sola consulta; los de una importación rechazada se pueden volver a subir
        $seen = PettyCashExpense::where('review_status', '!=', 'rejected')->whereIn('document_number', array_filter(array_column($rows, 'document_number')))
            ->get(['document_type', 'document_number', 'ruc'])->mapWithKeys(fn ($e) => [$key($e) => true])->all();
        foreach ($rows as $line => &$row) {
            $row['cash_box'] = $request->input('cash_box');
            $row['branch_id'] = $request->integer('branch_id');
            $validator = Validator::make($row, $rules, $messages, $attributes);
            if ($row['currency'] !== 'PEN') {
                $errors[$line] = "Fila {$line}: caja chica es en soles (moneda «{$row['currency']}»).";
            } elseif ($validator->fails()) {
                $errors[$line] = "Fila {$line}: " . $validator->errors()->first();
            } elseif (isset($pending[$line])) {
                $errors[$line] = "Fila {$line}: {$pending[$line]}";
            } elseif ($row['document_number']) {
                // Sin duplicados: el mismo comprobante no se registra dos veces
                if (isset($seen[$key($row)])) {
                    $errors[$line] = "Fila {$line}: el comprobante {$row['document_type']} {$row['document_number']} ya está registrado.";
                }
                $seen[$key($row)] = true;
            }
            unset($row['currency']);
        }
        unset($row);

        return [$rows, $errors, $unmatched];
    }

    /**
     * Responsable, empresa facturada y tipo de gasto de cada fila contra lo registrado. El responsable se reconoce por su
     * nombre, por lo elegido ahora o por lo que se eligió para ese nombre en una importación anterior; el tipo de gasto, por
     * la columna del Excel o por el habitual del concepto. Lo que no se reconoce no se adivina: se pide.
     *
     * @return array{0: array<int, array>, 1: array<int, string>, 2: array{responsibles: list<string>, concepts: list<string>}}
     */
    private function resolve(array $rows, Request $request, \Illuminate\Support\Collection $companies): array
    {
        $choices = json_decode((string) $request->input('choices'), true) ?: [];
        $names = array_values(array_unique(array_filter(array_column($rows, 'responsible_name'))));
        $people = $names ? User::get(['id', 'first_name', 'last_name'])->pluck('full_name', 'id')->all() : [];
        $before = PettyCashExpense::whereIn('responsible_name', $names)->orderBy('id')->pluck('responsible_id', 'responsible_name')->all();
        $responsible = [];
        $unmatched = ['responsibles' => [], 'concepts' => []];
        foreach ($names as $name) {
            $id = PettyCashImport::person($name, $people);
            if ($id || array_key_exists($name, $before)) {
                $responsible[$name] = $id ?? $before[$name];
                continue;
            }
            $unmatched['responsibles'][] = $name;
            $choice = (string) data_get($choices['responsibles'] ?? [], [$name]);
            if ($choice === 'externo') {
                $responsible[$name] = null; // no es colaborador: queda su nombre
            } elseif (isset($people[(int) $choice])) {
                $responsible[$name] = (int) $choice;
            }
        }

        $types = PettyCashConcept::whereNotNull('expense_type')->pluck('expense_type', 'name')->all();
        $pending = [];
        // Placa del Excel escrita con o sin guion o espacio (TG 545, TG-545)
        $plates = array_filter(array_column($rows, 'plate')) ? Vehicle::get(['id', 'plate'])->mapWithKeys(fn (Vehicle $v) => [Vehicle::plateKey($v->plate) => $v->id])->all() : [];
        foreach ($rows as $line => &$row) {
            $plate = $row['plate'];
            $row['vehicle_id'] = $plates[Vehicle::plateKey($plate)] ?? null;
            unset($row['plate']);
            $row['category'] = filled($row['category']) ? PettyCashConcept::normalize($row['category']) : null;
            $concept = $row['category'];
            if ($concept && ! $row['expense_type']) {
                $row['expense_type'] = $types[$concept] ?? (in_array($concept, PettyCashExpense::EXPENSE_TYPES, true) ? $concept : null);
                if (! $row['expense_type']) {
                    $unmatched['concepts'][$concept] = $concept;
                    $choice = data_get($choices['concepts'] ?? [], [$concept]);
                    $row['expense_type'] = in_array($choice, PettyCashExpense::EXPENSE_TYPES, true) ? $choice : null;
                }
            }
            $name = $row['responsible_name'];
            $row['responsible_id'] = $name ? ($responsible[$name] ?? null) : null;

            // Empresa del Excel por RUC o razón social; en blanco, la elegida para toda la importación
            $company = $row['billed_company'];
            $match = $company === null ? null : $companies->filter(fn ($t) => $t->ruc === $company || str_starts_with(PettyCashImport::key($t->company_name), PettyCashImport::key($company)));
            $row['billed_tenant_id'] = $company === null ? ($request->integer('billed_tenant_id') ?: null) : ($match->count() === 1 ? $match->first()->id : null);
            unset($row['billed_company']);

            $pending[$line] = match (true) {
                $company !== null && ! $row['billed_tenant_id'] => "la empresa «{$company}» no está entre tus empresas.",
                $name && ! array_key_exists($name, $responsible) => "elige a qué colaborador corresponde «{$name}».",
                $concept && ! $row['expense_type']               => "elige el tipo de gasto de «{$concept}».",
                $plate && ! $row['vehicle_id']                    => "la placa «{$plate}» no está registrada en Vehículos.",
                default                                          => null,
            };
        }
        unset($row);
        $unmatched['concepts'] = array_values($unmatched['concepts']);

        return [$rows, array_filter($pending), $unmatched];
    }

    /** La empresa actual y las demás a las que esta persona tiene acceso */
    private function companies(Request $request): \Illuminate\Support\Collection
    {
        $ids = \App\Modules\Core\Middleware\SetWebTenant::switchableTenants($request->user())->pluck('id')->push(current_tenant_id_or_null())->filter()->unique();

        return \App\Modules\Core\Models\Tenant::whereIn('id', $ids)->orderBy('company_name')->get(['id', 'company_name', 'ruc']);
    }

    public function template(): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'caja') . '.xlsx';
        PettyCashImport::template($path);

        return response()->download($path, 'plantilla-caja-chica.xlsx')->deleteFileAfterSend();
    }

    /**
     * Razón social de RUC nuevos en SUNAT (Migo de la empresa), antes de la transacción para no esperar la red con
     * la base bloqueada. Sin Migo configurado o si no responde, no hay alta: el gasto se importa igual.
     *
     * @return array<string, array{name: string, address: string, city: ?string}>
     */
    private function suppliersFromSunat(array $rucs): array
    {
        $migo = new \App\Modules\Integrations\Services\MigoLookup(\App\Modules\Core\Models\TenantSetting::forTenant(app(\App\Modules\Core\Services\TenantContext::class)->getOrNull()));
        if (! $rucs || ! $migo->enabled()) {
            return [];
        }
        $found = [];
        foreach (array_slice(array_values($rucs), 0, 50) as $ruc) { // ponytail: tope de 50 consultas por archivo
            if ($data = rescue(fn () => $migo->ruc($ruc), null, report: false)) {
                $found[$ruc] = $data;
            }
        }

        return $found;
    }

    /** Siguiente recibo correlativo de la empresa (llamar dentro de una transacción) */
    private function nextReceipt(): int
    {
        return (int) PettyCashExpense::withTrashed()->lockForUpdate()->max('receipt_number') + 1;
    }

    /**
     * Registro manual (informe Esolutionsnet 3.1): las reglas de siempre más agencia, movimiento, tipo de gasto,
     * concepto del maestro, medio de pago, sustento, colaborador o tercero, quién autoriza y moneda.
     */
    private function manual(Request $request, ?PettyCashExpense $current = null): array
    {
        [$rules, $messages, $names] = self::rules();
        $noSupport = $request->input('document_type') === PettyCashExpense::NO_SUPPORT;
        $colaborador = $request->input('beneficiary_type') === 'COLABORADOR';
        $data = $request->validate(array_merge($rules, [
            'branch_id'        => ['required', Rule::exists('branches', 'id')->where('tenant_id', current_tenant_id_or_null())],
            'movement'         => ['required', Rule::in(PettyCashExpense::MOVEMENTS)],
            'expense_type'     => ['required', Rule::in(PettyCashExpense::EXPENSE_TYPES)],
            'category'         => ['required', 'string', 'max:100'],
            'payment_method'   => ['required', Rule::in(PettyCashExpense::PAYMENT_METHODS)],
            'currency'         => ['required', Rule::in(array_keys(\App\Modules\Finance\Models\Requisition::CURRENCIES))],
            // Con sustento se exige el número del comprobante; sin sustento se guarda sin él
            'document_number'  => [$noSupport ? 'nullable' : 'required', 'string', 'max:50'],
            // DNI (8) o RUC (11) del colaborador o tercero
            'ruc'              => ['nullable', 'regex:/^(\d{8}|\d{11})$/'],
            'beneficiary_type' => ['nullable', Rule::in(PettyCashExpense::BENEFICIARY_TYPES)],
            'employee_id'      => [$colaborador ? 'required' : 'nullable', Rule::exists('users', 'id')->where('tenant_id', current_tenant_id_or_null())],
            'responsible_id'   => ['nullable', Rule::exists('users', 'id')->where('tenant_id', current_tenant_id_or_null())],
            // Al editar se respeta la que ya tenía, aunque quien edita no tenga acceso a esa empresa
            'billed_tenant_id' => ['nullable', Rule::in($this->companies($request)->pluck('id')->push($current?->billed_tenant_id)->filter()->all())],
            'vehicle_id'       => ['nullable', Rule::exists('vehicles', 'id')->where('tenant_id', current_tenant_id_or_null())->whereNull('deleted_at')],
            'authorized_by_id' => ['nullable', Rule::exists('signatories', 'user_id')->where('tenant_id', current_tenant_id_or_null())->where('is_active', true)->where('can_authorize', true)],
        ]), $messages + [
            'document_number.required' => 'Con sustento, indica el número del comprobante.',
            'ruc.regex'                => 'El DNI tiene 8 dígitos y el RUC 11.',
            'employee_id.required'     => 'Elige al colaborador.',
        ], $names + ['branch_id' => 'la agencia', 'movement' => 'el movimiento', 'expense_type' => 'el tipo de gasto', 'category' => 'el concepto',
            'payment_method' => 'el medio de pago', 'currency' => 'la moneda', 'document_number' => 'el número de comprobante', 'ruc' => 'el DNI o RUC',
            'employee_id' => 'el colaborador', 'authorized_by_id' => 'quién autoriza', 'responsible_id' => 'el responsable', 'billed_tenant_id' => 'la empresa facturada', 'vehicle_id' => 'la placa']);

        if ($noSupport) {
            $data['document_number'] = null;
        } else {
            // El mismo comprobante del mismo emisor no se registra dos veces
            $duplicate = PettyCashExpense::where('review_status', '!=', 'rejected')->where('document_type', $data['document_type'])->where('document_number', $data['document_number'])
                ->where('ruc', $data['ruc'] ?? null)->when($current, fn ($q) => $q->whereKeyNot($current->id))->value('receipt_number');
            if ($duplicate) {
                throw ValidationException::withMessages(['document_number' => "Ese comprobante ya está registrado (recibo N.º {$duplicate})."]);
            }
        }
        if ($colaborador) {
            $employee = User::find($data['employee_id']);
            $data['beneficiary'] = Str::limit($employee->full_name, 150, '');
            $data['ruc'] ??= preg_match('/^(\d{8}|\d{11})$/', (string) $employee->document_number) ? $employee->document_number : null;
        } else {
            $data['employee_id'] = null;
        }
        $data['category'] = PettyCashConcept::remember($data['category']);
        // Un responsable importado que no es colaborador conserva su nombre mientras no se elija a otro
        if ($data['responsible_id'] ?? null) {
            $data['responsible_name'] = Str::limit(User::find($data['responsible_id'])->full_name, 150, '');
        } elseif ($current?->responsible_id) {
            $data['responsible_name'] = null;
        }

        return $data;
    }

    /** Reglas del gasto: las mismas para el registro manual y para cada fila importada */
    private static function rules(): array
    {
        return [[
            'date'            => ['required', 'date', 'before_or_equal:today'],
            'description'     => ['required', 'string', 'max:250'],
            'category'        => ['nullable', 'string', 'max:100'],
            'beneficiary'     => ['nullable', 'string', 'max:150'],
            'document_type'   => ['required', Rule::in(PettyCashExpense::DOCUMENT_TYPES)],
            'document_number' => ['nullable', 'string', 'max:50'],
            'ruc'             => ['nullable', 'digits:11'],
            'amount'          => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'cash_box'        => ['required', Rule::in(PettyCashExpense::CASH_BOXES)],
            'voucher'         => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120', new SafeUpload],
        ], [
            'date.before_or_equal'   => 'La fecha no puede ser futura.',
            'amount.min'             => 'El monto debe ser mayor a cero.',
            'voucher.mimes'          => 'El comprobante debe ser PDF o imagen.',
            'voucher.max'            => 'El comprobante pesa más de 5 MB.',
        ], ['date' => 'la fecha', 'description' => 'el concepto', 'amount' => 'el monto', 'document_type' => 'el tipo de comprobante', 'cash_box' => 'la caja']];
    }
}
