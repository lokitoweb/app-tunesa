<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Core\Support\SpreadsheetRows;
use App\Modules\Finance\Models\PayrollSheet;
use App\Modules\Finance\Models\PayrollSheetRow;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Services\PettyCashImport;
use App\Modules\HR\Models\EmployeeProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Pagos de RRHH (FrmIplanilla + FrmRegrrhh). La planilla del periodo se prepara en la grilla o se carga desde
 * Excel, se corta (PayrollSheetWebController) y cada colaborador queda como una orden de pago PL-… en Tesorería:
 * misma programación, autorización de la persona designada, voucher y amortización que el resto.
 * Se paga a la cuenta verificada de su legajo (la CTS para el concepto CTS).
 *
 * Grilla del periodo (informe Esolutionsnet 12/12/2026, sección 4 y ADJ1): el personal activo que aún no
 * tiene el pago, con el monto guardado o el del periodo anterior y la cuenta del legajo para editarlos;
 * «Programar pago» deja las órdenes programadas el mismo día para la autorización de pagos y Tesorería.
 */
class PayrollPaymentWebController extends Controller
{
    public const MAX_ROWS = 2000;

    public const COLUMNS = [
        'DNI'                 => ['dni', ['dni', 'documento']],
        'Colaborador'         => ['name', ['colaborador', 'nombre', 'trabajador']],
        'Monto neto a pagar'  => ['amount', ['monto', 'neto', 'importe']],
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $period = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('period')) ? $request->query('period') : now(tenant_timezone())->format('Y-m');
        $concept = array_key_exists((string) $request->query('concept'), Requisition::PAYROLL_CONCEPTS) ? $request->query('concept') : 'HABERES';

        $user = $request->user();
        $sheets = PayrollSheet::of($period, $concept)->with(['rows.employee:id,first_name,last_name,document_number', 'saver:id,first_name,last_name',
            'cutter:id,first_name,last_name', 'generator:id,first_name,last_name'])->orderBy('number')->get();
        $draft = $sheets->firstWhere('status', 'draft');
        $stamp = fn ($who, $at) => $at ? trim($who?->full_name . ' · ' . $at->timezone(tenant_timezone())->format('d/m/Y H:i'), ' ·') : null;
        // Cuenta completa para quien opera con ella, enmascarada para el resto (misma regla que Tesorería)
        $mask = fn (?string $n) => EmployeeProfile::accountFor($n, $user);
        $payments = Requisition::with(['employee:id,first_name,last_name,document_number,position,scope_branch_id,email', 'employee.profile',
            'employee.primaryBranch:branches.id,name,city', 'employee.assignedBranch:id,name,city',
            'paymentInstallments:id,requisition_id,installment,amount,paid_amount,status,scheduled_for,authorized_at,paid_at'])
            ->whereNotNull('payroll_concept')->where('payroll_period', $period)
            ->orderBy('payroll_concept')->orderBy('id')->get()
            ->map(function (Requisition $r) use ($mask) {
                $p = $r->paymentInstallments->first();
                $account = $r->payrollAccount();
                $branch = $r->employee?->primaryBranch->first() ?? $r->employee?->assignedBranch;

                // Columnas de sisgere FrmRegrrhh › Planilla: # Operación, Colaborador, Orden Pago, F. Prog, F. Pago, Ciudad, Cargo, Monto a depositar, Banco, CCI
                return [
                    'id' => $r->id, 'code' => $r->code(), 'concept' => $r->payroll_concept, 'amount' => (float) $r->amount,
                    'employee' => $r->employee?->full_name, 'dni' => $r->employee?->document_number,
                    'order' => $p?->scheduled_for ? sprintf('OP-%s-%02d', $r->orderNumber(), $p->installment) : null, 'installment_id' => $p?->id,
                    'scheduled_for' => $p?->scheduled_for?->format('d/m/Y'), 'paid_at' => $p?->paid_at?->format('d/m/Y'),
                    'city' => $branch?->city ?: $branch?->name, 'branch' => $branch?->name, 'position' => $r->employee?->position, 'email' => $r->employee?->email,
                    'can_schedule' => $p && ! $p->scheduled_for && $r->stage === 'ordered',
                    'bank' => $account['bank'], 'cci' => $mask($account['cci'] ?: $account['number']),
                    'account' => $account['number'] ? trim($account['bank'] . ' ' . EmployeeProfile::mask($account['number'])) : null, 'verified' => $account['verified'],
                    'paid' => (float) ($p?->paid_amount ?? 0),
                    'status' => match (true) {
                        $r->stage === 'paid' => 'Pagado',
                        (float) ($p?->paid_amount ?? 0) > 0 => 'Amortizado',
                        (bool) $p?->authorized_at => 'Autorizado',
                        (bool) $p?->scheduled_for => 'Programado',
                        default => 'Por programar',
                    },
                ];
            });

        // Como el ERP de escritorio: activos que no están en la planilla de haberes del periodo (posibles bajas)
        $missing = $payments->where('concept', 'HABERES')->isEmpty() ? collect() : User::where('status', 'active')
            ->whereNotIn('role', ['super_admin'])->whereNotNull('document_number')
            ->whereNotIn('id', Requisition::where('payroll_period', $period)->where('payroll_concept', 'HABERES')->select('employee_id'))
            ->orderBy('first_name')->limit(100)->get(['id', 'first_name', 'last_name', 'document_number'])
            ->map(fn (User $u) => ['name' => $u->full_name, 'dni' => $u->document_number]);

        return Inertia::render('Finance/Pages/PayrollPayments/Index', [
            'period'   => $period,
            'payments' => $payments,
            // Cabecera de FrmRegrrhh: NRO COLABORADORES, SUELDO ACUMULADO y SUELDOS A PAGAR (lo que aún falta pagar)
            // SUELDO ACUMULADO: lo ya pagado en el periodo (ADJ1); SUELDOS A PAGAR en pantalla es la suma de los marcados
            'summary'  => ['employees' => $payments->pluck('dni')->unique()->count(), 'accumulated' => round($payments->sum('paid'), 2),
                'to_pay' => round($payments->where('status', '!=', 'Pagado')->sum(fn ($p) => $p['amount'] - $p['paid']), 2)],
            'totals'   => $payments->groupBy('concept')->map(fn ($g) => ['count' => $g->count(), 'total' => round($g->sum('amount'), 2), 'paid' => round($g->sum('paid'), 2)]),
            'missing'  => $missing,
            'concept'  => $concept,
            'staff'    => $this->staff($period, $concept, $user, $draft, propose: $sheets->isEmpty()),
            // Borrador que se está preparando y cortes del periodo y concepto, con quién y cuándo
            'draft'    => ['version' => $draft?->version ?? 0, 'saved' => $draft?->version ? $stamp($draft->saver, $draft->updated_at) : null],
            'cuts'     => $sheets->where('status', '!=', 'draft')->map(fn (PayrollSheet $s) => [
                'id' => $s->id, 'number' => $s->number, 'status' => $s->status, 'cut' => $stamp($s->cutter, $s->cut_at), 'generated' => $stamp($s->generator, $s->generated_at),
                'total' => round((float) $s->rows->sum('amount'), 2),
                'rows' => $s->rows->map(fn (PayrollSheetRow $r) => ['id' => $r->id, 'employee' => $r->employee?->full_name, 'dni' => $r->employee?->document_number, 'amount' => (float) $r->amount]),
            ])->values(),
            'concepts' => Requisition::PAYROLL_CONCEPTS,
            'periods'  => Requisition::whereNotNull('payroll_concept')->distinct()->orderByDesc('payroll_period')->limit(24)->pluck('payroll_period'),
            'today'    => now(tenant_timezone())->toDateString(),
            'can'      => ['employees' => $user->hasPermission('users.manage'), 'requisitions' => $user->hasPermission('requisitions.create'), 'treasury' => $user->hasPermission('treasury.view'),
                // Aprobar la cuenta es de RR. HH.: mismo permiso y ruta que en el legajo
                'verify' => $user->hasPermission('profiles.manage'), 'cut' => $user->hasPermission('payroll.cut')],
        ]);
    }

    /** Carga los montos del Excel en el borrador del periodo: todo o nada, colaboradores por DNI. No genera pagos: eso pasa por el corte */
    public function import(Request $request): RedirectResponse
    {
        $tenant = app(TenantContext::class)->getOrNull();
        abort_unless($tenant, 422, 'Elige una empresa.');
        $data = $request->validate([
            'file'     => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
            'period'   => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'concept'  => ['required', Rule::in(array_keys(Requisition::PAYROLL_CONCEPTS))],
        ], ['file.mimes' => 'Sube la planilla en Excel (.xlsx, .xls) o CSV.', 'period.regex' => 'El periodo no es válido.'],
            ['file' => 'el archivo', 'period' => 'el periodo', 'concept' => 'el concepto']);

        try {
            $rows = SpreadsheetRows::read($request->file('file')->getRealPath(), self::COLUMNS);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'No se pudo leer el archivo. Usa la plantilla.']);
        }
        if (! $rows) {
            throw ValidationException::withMessages(['file' => 'La planilla no tiene filas.']);
        }
        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => 'Máximo ' . self::MAX_ROWS . ' filas por archivo.']);
        }

        // Colaboradores por DNI y pagos ya emitidos del periodo/concepto, en dos consultas
        $dnis = array_map(fn ($r) => trim((string) ($r['dni'] ?? '')), $rows);
        $employees = User::whereIn('document_number', array_filter($dnis))->get()->keyBy('document_number');
        // withTrashed: el índice único (empresa, colaborador, periodo, concepto) también cuenta los eliminados
        $already = Requisition::withTrashed()->where(['payroll_period' => $data['period'], 'payroll_concept' => $data['concept']])->pluck('employee_id')->flip();
        $waiting = PayrollSheet::cutEmployees($data['period'], $data['concept'])->pluck('employee_id')->flip();
        $liquidation = $data['concept'] === 'LIQUIDACION';

        $errors = [];
        $seen = [];
        $valid = [];
        foreach ($rows as $line => $row) {
            $dni = trim((string) ($row['dni'] ?? ''));
            $amount = PettyCashImport::amount($row['amount'] ?? null);
            $employee = $employees[$dni] ?? null;
            $error = match (true) {
                ! preg_match('/^\d{8}$/', $dni)                       => "el DNI «{$dni}» debe tener 8 dígitos",
                isset($seen[$dni])                                   => "el DNI {$dni} está repetido en la planilla",
                ! $employee                                          => "no hay un colaborador con DNI {$dni}: regístralo primero en Colaboradores",
                ! $liquidation && $employee->status !== 'active'     => "{$employee->full_name} no está activo (usa el concepto Liquidación)",
                ! is_numeric($amount) || (float) $amount <= 0        => 'el monto debe ser mayor a cero',
                isset($already[$employee->id])                       => "{$employee->full_name} ya tiene este pago en el periodo",
                isset($waiting[$employee->id])                       => "{$employee->full_name} ya está en un corte por generar",
                default                                              => null,
            };
            $seen[$dni] = true;
            if ($error) {
                $errors[] = "Fila {$line}: {$error}.";
                if (count($errors) >= 20) {
                    break;
                }
                continue;
            }
            $valid[$employee->id] = round((float) $amount, 2);
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => implode("\n", $errors)]); // Inertia envía un mensaje por campo
        }

        $sheet = DB::transaction(function () use ($valid, $data, $request) {
            $sheet = PayrollSheet::draftFor($data['period'], $data['concept']);
            $sheet->rows()->whereIn('employee_id', array_keys($valid))->delete(); // el Excel manda sobre lo que tenían esas personas
            $sheet->rows()->createMany(array_map(fn ($id, $amount) => ['employee_id' => $id, 'amount' => $amount], array_keys($valid), $valid));
            $sheet->update(['version' => $sheet->version + 1, 'saved_by' => $request->user()->id]);

            return $sheet;
        });
        $total = round(array_sum($valid), 2);
        $this->audit->log('payroll.imported', $sheet, ['period' => $data['period'], 'concept' => $data['concept'], 'rows' => count($valid), 'total' => $total]);

        return redirect()->route('payroll-payments.index', ['period' => $data['period'], 'concept' => $data['concept']])
            ->with('success', count($valid) . ' montos de ' . Requisition::PAYROLL_CONCEPTS[$data['concept']] . ' cargados en la planilla por S/ ' . number_format($total, 2) . '. Revísalos y haz el corte.');
    }

    /**
     * Personal activo sin el pago del periodo y concepto («Mostrar personal» de ADJ1), y quien esté en el borrador
     * (liquidaciones de cesados): el monto guardado y la cuenta del legajo, para editarlos antes del corte. Solo al empezar la
     * planilla ($propose) se sugiere el monto del último periodo con ese concepto o el sueldo base: después de guardar, importar
     * o cortar, quien no tiene monto queda en blanco para que nadie se cuele en un pago.
     */
    private function staff(string $period, string $concept, User $viewer, ?PayrollSheet $draft, bool $propose): array
    {
        $saved = $draft ? $draft->rows->pluck('amount', 'employee_id') : collect();
        $done = Requisition::withTrashed()->where(['payroll_period' => $period, 'payroll_concept' => $concept])->pluck('employee_id');
        $employees = User::with(['profile', 'primaryBranch:branches.id,name,city', 'assignedBranch:id,name,city'])
            ->where(fn ($q) => $q->where('status', 'active')->orWhereIn('id', $saved->keys()))->whereNotIn('role', ['super_admin'])->whereNotNull('document_number')
            ->whereNotIn('id', $done)->whereNotIn('id', PayrollSheet::cutEmployees($period, $concept))->orderBy('first_name')->orderBy('last_name')->limit(self::MAX_ROWS)->get();
        // Último monto de ese concepto por colaborador, en una consulta
        $last = Requisition::where('payroll_concept', $concept)->where('payroll_period', '<', $period)->whereIn('employee_id', $employees->modelKeys())
            ->orderBy('payroll_period')->get(['employee_id', 'amount'])->keyBy('employee_id');

        $reviewers = User::withoutGlobalScopes()->whereIn('id', $employees->pluck('profile.payment_verified_by')->filter()->unique())
            ->get(['id', 'first_name', 'last_name'])->pluck('full_name', 'id');

        return $employees->map(function (User $u) use ($propose, $saved, $last, $concept, $viewer, $reviewers) {
            $probe = new Requisition(['payroll_concept' => $concept]);
            $probe->setRelation('employee', $u);
            $account = $probe->payrollAccount();
            $branch = $u->primaryBranch->first() ?? $u->assignedBranch;

            return [
                'employee_id' => $u->id, 'employee' => $u->full_name, 'dni' => $u->document_number, 'email' => $u->email,
                'branch' => $branch?->name, 'city' => $branch?->city ?: $branch?->name, 'position' => $u->position,
                'amount' => match (true) {
                    isset($saved[$u->id]) => (float) $saved[$u->id],
                    ! $propose           => null,
                    isset($last[$u->id])  => (float) $last[$u->id]->amount,
                    default               => $u->base_salary ? (float) $u->base_salary : null,
                },
                'bank' => $account['bank'], 'account' => EmployeeProfile::accountFor($account['number'], $viewer), 'cci' => EmployeeProfile::accountFor($account['cci'], $viewer),
                'verified' => $account['verified'],
                // none | pending | rejected | verified, con quién y cuándo la revisó
                'account_status' => ! $account['number'] ? 'none' : (in_array($u->profile->payment_info_status, ['verified', 'rejected'], true) ? $u->profile->payment_info_status : 'pending'),
                'reviewed' => $u->profile?->payment_verified_at ? trim($reviewers->get($u->profile->payment_verified_by) . ' · ' . $u->profile->payment_verified_at->timezone(tenant_timezone())->format('d/m/Y H:i'), ' ·') : null,
                'rejection' => $u->profile?->payment_rejection_reason,
                'can_verify' => $viewer->canManage($u),
            ];
        })->values()->all();
    }

    /**
     * «Programar pago» (ADJ1, paso 5): los marcados quedan programados hoy, el mismo día, para que la persona
     * designada los autorice y Tesorería los pague.
     */
    public function schedule(Request $request): RedirectResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:' . self::MAX_ROWS], 'ids.*' => ['integer', 'distinct']],
            ['ids.required' => 'Marca a los colaboradores que se van a pagar.']);
        $today = now(tenant_timezone())->toDateString();
        $rows = \App\Modules\Finance\Models\PaymentInstallment::with('requisition')->whereKey($data['ids'])->whereNull('scheduled_for')
            ->whereHas('requisition', fn ($q) => $q->whereNotNull('payroll_concept')->where('stage', 'ordered'))->get();
        abort_if($rows->count() !== count($data['ids']), 422, 'Algún pago ya está programado o pagado. Actualiza la pantalla.');

        DB::transaction(fn () => $rows->each(fn ($p) => $p->update(['scheduled_for' => $today, 'scheduled_by' => $request->user()->full_name])));
        $this->audit->log('payroll.scheduled', null, ['installments' => $rows->modelKeys(), 'scheduled_for' => $today, 'total' => round($rows->sum('amount'), 2)]);

        return back()->with('success', $rows->count() . ' pago(s) programados para hoy: pasan a la autorización de pagos y luego a Tesorería.');
    }

    public function template(): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'pl') . '.xlsx';
        SpreadsheetRows::template($path, 'Planilla', self::COLUMNS, ['45871236', 'Ana Ruiz Pérez', 2350.75]);

        return response()->download($path, 'plantilla-planilla.xlsx')->deleteFileAfterSend();
    }
}
