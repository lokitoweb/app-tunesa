<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Middleware\SetWebTenant;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Finance\Models\CompanyBankAccount;
use App\Modules\Finance\Models\FixedCost;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Services\FixedCostImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Costos fijos (Frmcostos del ERP de escritorio): arrendamientos, leasing,
 * seguros, préstamos... Un registro genera N cuotas mensuales del mismo lote;
 * cada cuota se ajusta, anula o paga por separado.
 */
class FixedCostWebController extends Controller
{
    /** Solo los mensajes propios de costos fijos; los genéricos vienen de lang/es/validation.php */
    private const MESSAGES = [
        'paid_at.before_or_equal' => 'La fecha de pago no puede ser futura.',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? $request->query('month') : now(tenant_timezone())->format('Y-m');
        $class = in_array($request->query('classification'), FixedCost::CLASSIFICATIONS, true) ? $request->query('classification') : null;
        $start = Carbon::parse("{$month}-01");
        $query = fn () => FixedCost::whereBetween('date', [$start->toDateString(), $start->copy()->endOfMonth()->toDateTimeString()]) // fin del día: SQLite guarda la fecha con hora
            ->when($class, fn ($q) => $q->where('classification', $class));

        $rows = $query()->with(['branch:id,name', 'companyAccount:id,bank,account_number,currency,alias', 'payment:id,fixed_cost_id,code,series,number,stage'])->orderBy('date')->orderBy('id')->get();
        if ($request->boolean('export')) {
            $path = tempnam(sys_get_temp_dir(), 'cf') . '.xlsx';
            \App\Modules\Core\Support\SpreadsheetRows::export($path, "Costos fijos {$month}", ['Fecha', 'Agencia', 'Clasificación', 'A quién se paga', 'Detalle', 'Cuota', 'Moneda', 'Monto', 'Estado', 'Pagado el', 'Cuenta de origen', 'N.º operación'],
                $rows->map(fn (FixedCost $c) => [$c->date->format('d/m/Y'), $c->branch?->name, $c->classification, $c->supplier_name, $c->detail, $c->installment, $c->currency, (float) $c->amount,
                    ! $c->is_active ? 'Anulada' : ($c->paid_at ? 'Pagada' : 'Pendiente'), $c->paid_at?->format('d/m/Y'), $c->companyAccount?->label(), $c->operation_number]));

            return response()->download($path, "costos-fijos-{$month}.xlsx")->deleteFileAfterSend();
        }
        $sum = fn ($items) => $items->groupBy('currency')->map(fn ($g) => round((float) $g->sum('amount'), 2));
        $active = $rows->where('is_active', true);
        // «Cuota 13 de 24»: la última cuota del lote (un lote importado del ERP puede empezar en la cuota 13)
        $ofBatch = FixedCost::whereIn('batch', $rows->pluck('batch')->unique())->toBase()
            ->selectRaw('batch, max(installment) as total')->groupBy('batch')->pluck('total', 'batch');

        return Inertia::render('Finance/Pages/FixedCosts/Index', [
            'costs'      => $rows->map(fn (FixedCost $c) => [
                ...$c->only(['id', 'supplier_id', 'classification', 'supplier_name', 'bank', 'account_number', 'detail', 'currency', 'installment', 'batch', 'is_active', 'operation_number']),
                'payment'  => $c->payment ? ['id' => $c->payment->id, 'code' => $c->payment->code()] : null,
                'amount'   => (float) $c->amount,
                'branch'   => $c->branch?->name,
                'date'     => $c->date->toDateString(),
                'of'       => (int) ($ofBatch[$c->batch] ?? 1),
                'paid_at'  => $c->paid_at?->format('d/m/Y'),
                'account'  => $c->companyAccount?->label(),
            ]),
            'totals'     => [
                'all'     => $sum($active),
                'paid'    => $sum($active->whereNotNull('paid_at')),
                'pending' => $sum($active->whereNull('paid_at')),
            ],
            'filters'    => ['month' => $month, 'classification' => $class],
            'options'    => ['classifications' => FixedCost::CLASSIFICATIONS, 'currencies' => Requisition::CURRENCIES,
                'payment_methods' => Requisition::PAYMENT_METHODS, 'cash_flow_concepts' => config('finance.cash_flow_concepts')],
            'branches'   => Branch::orderBy('name')->get(['id', 'name']),
            'suppliers'  => Supplier::where('is_active', true)->orderBy('name')->limit(1000)->get(['id', 'name']),
            'accounts'   => CompanyBankAccount::where('is_active', true)->orderBy('bank')->get()->map(fn ($a) => ['id' => $a->id, 'label' => $a->label()]),
            'today'      => now(tenant_timezone())->toDateString(),
        ]);
    }

    /** Registra el costo y genera sus cuotas mensuales (DateAdd Month del ERP) */
    public function store(Request $request): RedirectResponse
    {
        abort_unless(current_tenant_id_or_null(), 422, 'Elige una empresa.');
        $data = $request->validate([
            'classification' => ['required', Rule::in(FixedCost::CLASSIFICATIONS)],
            'supplier_id'    => ['nullable', Rule::exists('suppliers', 'id')->where('tenant_id', current_tenant_id_or_null())->whereNull('deleted_at')],
            'supplier_name'  => ['required_without:supplier_id', 'nullable', 'string', 'max:250'],
            'branch_id'      => ['nullable', Rule::exists('branches', 'id')->where('tenant_id', current_tenant_id_or_null())->whereNull('deleted_at')],
            'bank'           => ['nullable', 'string', 'max:50'],
            'account_number' => ['nullable', 'string', 'max:100'],
            'detail'         => ['required', 'string', 'max:250'],
            'date'           => ['required', 'date'],
            'amount'         => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'currency'       => ['required', Rule::in(array_keys(Requisition::CURRENCIES))],
            'installments'   => ['required', 'integer', 'min:1', 'max:60'],
        ], self::MESSAGES + ['supplier_name.required_without' => 'Elige un proveedor o escribe a quién se paga.'], [
            'classification' => 'la clasificación', 'detail' => 'el detalle', 'date' => 'la primera fecha', 'amount' => 'el monto por cuota',
            'installments' => 'el número de cuotas', 'branch_id' => 'la agencia',
        ]);

        if ($data['supplier_id'] ?? null) {
            $data['supplier_name'] = Supplier::find($data['supplier_id'])->name;
        }

        $batch = DB::transaction(fn () => FixedCost::issue(collect($data)->except('installments')->all(), FixedCost::dueDates($data['date'], (int) $data['installments'])));
        $this->audit->log('fixed_cost.created', null, ['batch' => $batch, 'detail' => $data['detail'], 'installments' => $data['installments']]);

        return back()->with('success', $data['installments'] > 1 ? "Costo fijo registrado con {$data['installments']} cuotas mensuales." : 'Costo fijo registrado.');
    }

    /** Plantilla de Excel para cargar los costos fijos del año (HAL-08) */
    public function template(): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'cf') . '.xlsx';
        FixedCostImport::template($path, $this->company());

        return response()->download($path, 'plantilla-costos-fijos.xlsx')->deleteFileAfterSend();
    }

    /** Lo que se generaría con el archivo, con sus errores y totales; no guarda nada */
    public function preview(Request $request): JsonResponse
    {
        [$rows, $errors, $others] = $this->readImport($request);
        $good = array_diff_key($rows, $errors);
        $branches = Branch::pluck('name', 'id');
        $totals = [];
        foreach ($good as $row) {
            foreach ($row['dates'] as $date) {
                $slot = substr($date, 0, 4) . ' ' . $row['currency'];
                $totals[$slot] = round(($totals[$slot] ?? 0) + (float) $row['amount'], 2);
            }
        }
        ksort($totals);

        return response()->json([
            'count' => count($rows), 'valid' => count($good), 'invalid' => count($errors), 'others' => $others,
            'installments' => array_sum(array_map(fn ($r) => count($r['dates']), $good)),
            'totals' => array_map(fn ($slot, $total) => ['year' => substr($slot, 0, 4), 'currency' => substr($slot, 5), 'total' => $total], array_keys($totals), $totals),
            'errors' => array_values(array_slice($errors, 0, 50)),
            'rows'   => array_map(fn ($line, $r) => array_intersect_key($r, array_flip(['classification', 'detail', 'supplier_name', 'currency'])) + [
                'line' => $line, 'branch' => $branches[$r['branch_id']] ?? null, 'amount' => is_numeric($r['amount']) ? (float) $r['amount'] : null,
                'installments' => $r['installments'], 'first' => $r['dates'][0] ?? null, 'last' => end($r['dates']) ?: null, 'error' => $errors[$line] ?? null,
            ], array_keys($rows), $rows),
        ]);
    }

    /** Todo o nada: con una fila mal no se guarda ninguna */
    public function import(Request $request): RedirectResponse
    {
        [$installments, $count, $batches] = DB::transaction(function () use ($request) {
            // Quien importe a la vez espera aquí y luego ve lo ya registrado como repetido
            Tenant::whereKey(current_tenant_id_or_null())->lockForUpdate()->first();
            [$rows, $errors] = $this->readImport($request);
            if ($errors) {
                throw ValidationException::withMessages(['file' => implode("\n", array_slice($errors, 0, 20))]);
            }
            $installments = 0;
            $batches = [];
            $supplierOf = function (array $row): ?int {
                if ($row['ruc'] && ! $row['supplier_id']) {
                    // Proveedor nuevo, o uno eliminado que vuelve a usarse
                    $supplier = Supplier::withTrashed()->firstOrCreate(['ruc' => $row['ruc']], ['name' => $row['supplier_name'], 'is_active' => true]);
                    $supplier->trashed() && $supplier->restore();

                    return $supplier->id;
                }

                return $row['supplier_id'];
            };
            if (array_key_exists('installment', current($rows))) {
                // Exportación de cuotas del ERP: cada fila es una cuota; las del mismo costo comparten lote
                foreach (FixedCostImport::batches($rows) as $items) {
                    $first = $items[0];
                    $common = ['supplier_id' => $supplierOf($first)] + array_intersect_key($first, array_flip(['classification', 'detail', 'supplier_name', 'branch_id', 'currency']));
                    $batches[] = FixedCost::issueInstallments($common, array_map(fn ($r) => array_intersect_key($r, array_flip(['date', 'amount', 'installment', 'bank', 'account_number',
                        'detraction_amount', 'detraction_percent', 'detraction_number'])), $items));
                    $installments += count($items);
                }

                return [$installments, count($batches), $batches];
            }
            foreach ($rows as $row) {
                $row['supplier_id'] = $supplierOf($row);
                $batches[] = FixedCost::issue(array_intersect_key($row, array_flip(['classification', 'detail', 'supplier_id', 'supplier_name', 'branch_id', 'amount', 'currency'])), $row['dates']);
                $installments += count($row['dates']);
            }

            return [$installments, count($rows), $batches];
        });
        // Los lotes creados quedan en la auditoría: así se ubica (y se anula) todo lo de una importación
        $this->audit->log('fixed_cost.imported', null, ['rows' => $count, 'installments' => $installments, 'batches' => $batches]);

        return back()->with('success', "{$count} costos fijos importados con {$installments} cuotas mensuales.");
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: array<int, string>, 2: int} */
    private function readImport(Request $request): array
    {
        $tenant = $this->company();
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120']], ['file.mimes' => 'Sube la plantilla en Excel (.xlsx, .xls) o CSV.'], ['file' => 'el archivo']);
        try {
            $result = FixedCostImport::check($request->file('file')->getRealPath(), $tenant, SetWebTenant::switchableTenants($request->user())->push($tenant)->unique('id'));
        } catch (\PhpOffice\PhpSpreadsheet\Exception) {
            throw ValidationException::withMessages(['file' => 'No se pudo leer el archivo. Usa la plantilla.']);
        }
        if (! $result[0]) {
            throw ValidationException::withMessages(['file' => $result[2] ? 'Todas las filas son de otra empresa: elígela arriba y vuelve a subir el archivo.' : 'El archivo no tiene costos fijos.']);
        }
        if (count($result[0]) > FixedCostImport::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'Máximo ' . FixedCostImport::MAX_ROWS . ' filas por archivo.']);
        }

        return $result;
    }

    private function company(): Tenant
    {
        abort_unless(current_tenant_id_or_null(), 422, 'Elige una empresa.');

        return Tenant::findOrFail(current_tenant_id_or_null());
    }

    /** Ajusta una cuota (ACTUALIZAR_cf) */
    public function update(Request $request, int $id): RedirectResponse
    {
        $cost = $this->unpaid($id);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            'date'   => ['required', 'date'],
            'detail' => ['required', 'string', 'max:250'],
        ], self::MESSAGES, ['amount' => 'el monto', 'date' => 'la fecha', 'detail' => 'el detalle']);

        $cost->update($data + ['period' => Carbon::parse($data['date'])->format('Y-m')]);
        $this->audit->log('fixed_cost.updated', $cost, ['batch' => $cost->batch, 'installment' => $cost->installment]);

        return back()->with('success', 'Cuota actualizada.');
    }

    /** Anula la cuota o las que faltan del lote (ANULAR_COSTOFIJO) */
    public function cancel(Request $request, int $id): RedirectResponse
    {
        $cost = $this->unpaid($id);
        $rest = $request->boolean('rest');

        $count = FixedCost::where('batch', $cost->batch)->whereNull('paid_at')->where('is_active', true)
            ->when($rest, fn ($q) => $q->where('installment', '>=', $cost->installment), fn ($q) => $q->whereKey($cost->id))
            ->update(['is_active' => false]);
        $this->audit->log('fixed_cost.cancelled', $cost, ['batch' => $cost->batch, 'from' => $cost->installment, 'count' => $count]);

        return back()->with('success', $count > 1 ? "{$count} cuotas anuladas." : 'Cuota anulada.');
    }

    /**
     * Envía la cuota a Tesorería como pago directo PG-… (sisgere FrmReqProg: cada cuota era una ODP).
     * Allí se programa, la autoriza la persona designada y otra la paga con voucher; al pagarse,
     * la cuota queda pagada sola. Antes se marcaba pagada aquí mismo, sin autorización ni voucher.
     */
    public function send(Request $request, int $id): RedirectResponse
    {
        $cost = $this->unpaid($id);
        abort_unless($cost->is_active, 422, 'La cuota está anulada.');
        $tenant = \App\Modules\Core\Models\Tenant::findOrFail($cost->tenant_id);
        $data = $request->validate([
            // Por defecto el proveedor del costo; si se registró solo con nombre, hay que elegirlo
            'supplier_id'       => ['required', Rule::exists('suppliers', 'id')->where('tenant_id', $cost->tenant_id)->where('is_active', true)->whereNull('deleted_at')],
            'due_date'          => ['required', 'date'],
            'payment_method'    => ['required', Rule::in(Requisition::PAYMENT_METHODS)],
            'cash_flow_concept' => ['nullable', Rule::in(Requisition::cashFlowConcepts())],
            'file'              => ['nullable', 'file', 'mimes:pdf', 'max:5120', \App\Modules\Core\Rules\SafeUpload::pdf()],
        ], ['exists' => 'Elige un proveedor activo.', 'file.mimes' => 'El documento debe ser PDF.'],
            ['supplier_id' => 'el proveedor', 'due_date' => 'el vencimiento', 'payment_method' => 'la forma de pago']);

        $defaults = config('finance.cash_flow_defaults.fixed_cost');
        $path = $request->file('file')?->store("finance/{$tenant->id}/invoices", TreasuryWebController::VOUCHER_DISK);
        try {
            $r = \App\Modules\Finance\Services\DirectPayments::create($tenant, $request->user(), [
                'supplier_id'       => $data['supplier_id'],
                'detail'            => "Costo fijo · {$cost->classification} · {$cost->detail} (cuota {$cost->installment})",
                'document_type'     => 'ORDP', 'document_number' => null, 'document_date' => now(tenant_timezone())->toDateString(),
                'currency'          => $cost->currency, 'amount' => (float) $cost->amount, 'due_date' => $data['due_date'],
                'payment_method'    => $data['payment_method'],
                'cash_flow_concept' => $data['cash_flow_concept'] ?? ($defaults[$cost->classification] ?? $defaults['*']),
            ], $path, $cost);
        } catch (\Throwable $e) {
            if ($path) {
                \Illuminate\Support\Facades\Storage::disk(TreasuryWebController::VOUCHER_DISK)->delete($path);
            }
            throw $e;
        }
        $this->audit->log('fixed_cost.sent', $cost, ['batch' => $cost->batch, 'installment' => $cost->installment, 'payment' => $r->code()]);

        return back()->with('success', "Cuota enviada a Tesorería como {$r->code()}: queda por programar y autorizar.");
    }

    private function unpaid(int $id): FixedCost
    {
        $cost = FixedCost::findOrFail($id);
        abort_if($cost->paid_at, 422, 'La cuota ya está pagada.');
        abort_if($cost->payment()->exists(), 422, 'La cuota ya está en Tesorería: se gestiona desde allí.');

        return $cost;
    }
}
