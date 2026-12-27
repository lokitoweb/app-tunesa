<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Finance\Models\PayrollSheet;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Services\PayrollPaymentIssuer;
use App\Modules\HR\Models\EmployeeProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Hoja de planilla (informe de pruebas Esolutionsnet, HAL-02): preparar y guardar el borrador, hacer el corte y
 * generar los pagos con los montos cortados. Un corte cerrado no cambia: lo nuevo va al siguiente. Mientras no se
 * generen sus pagos se puede reabrir con motivo.
 */
class PayrollSheetWebController extends Controller
{
    public function __construct(private readonly AuditLogger $audit, private readonly PayrollPaymentIssuer $issuer) {}

    /** Guarda los montos del borrador; la cuenta escrita en la grilla queda en el legajo, verificada por RR. HH. */
    public function save(Request $request): RedirectResponse
    {
        $this->store($request, cut: false);

        return back()->with('success', 'Planilla guardada. Puedes retomarla cuando quieras: aún no se genera ningún pago.');
    }

    /** Guarda y cierra la planilla con quienes tienen monto; el resto sigue en la lista para el siguiente corte */
    public function cut(Request $request): RedirectResponse
    {
        $sheet = $this->store($request, cut: true);

        return back()->with('success', "Corte N.º {$sheet->number} hecho: {$sheet->rows()->count()} colaborador(es) por S/ " . number_format((float) $sheet->rows()->sum('amount'), 2) . '. Revisa y genera los pagos.');
    }

    private function store(Request $request, bool $cut): PayrollSheet
    {
        abort_unless(app(TenantContext::class)->getOrNull(), 422, 'Elige una empresa.');
        $data = $request->validate([
            'period'                     => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'concept'                    => ['required', Rule::in(array_keys(Requisition::PAYROLL_CONCEPTS))],
            'version'                    => ['required', 'integer', 'min:0'],
            'rows'                       => ['required', 'array', 'min:1', 'max:' . PayrollPaymentWebController::MAX_ROWS],
            'rows.*.employee_id'         => ['required', 'integer', 'distinct'],
            'rows.*.amount'              => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'rows.*.bank_name'           => ['nullable', 'string', 'max:100'],
            'rows.*.bank_account_number' => ['nullable', 'string', 'regex:/^[0-9\- ]{6,30}$/'],
            'rows.*.interbank_code'      => ['nullable', 'string', 'regex:/^[0-9\- ]{10,30}$/'],
        ], ['rows.required' => 'No hay colaboradores en la planilla.', 'period.regex' => 'El periodo no es válido.',
            'rows.*.amount.min' => 'El monto no puede ser negativo.', 'rows.*.bank_account_number.regex' => 'La cuenta solo lleva números (6 a 30).',
            'rows.*.interbank_code.regex' => 'El CCI solo lleva números (10 a 30).'],
            ['rows.*.amount' => 'el monto', 'rows.*.bank_account_number' => 'la cuenta', 'rows.*.interbank_code' => 'el CCI']);
        ['period' => $period, 'concept' => $concept] = $data;
        $hr = $request->user();

        $sheet = DB::transaction(function () use ($data, $period, $concept, $hr, $cut) {
            $sheet = PayrollSheet::draftFor($period, $concept);
            if ($sheet->version !== (int) $data['version']) {
                throw ValidationException::withMessages(['rows' => 'Otra persona cambió esta planilla mientras la editabas. Actualiza la pantalla para ver sus montos.']);
            }
            $employees = User::with('profile')->whereIn('id', array_column($data['rows'], 'employee_id'))->get()->keyBy('id');
            $waiting = PayrollSheet::cutEmployees($period, $concept)->pluck('employee_id')->flip();
            $errors = [];
            $amounts = [];
            foreach ($data['rows'] as $i => $row) {
                $employee = $employees[$row['employee_id']] ?? null;
                $amount = round((float) ($row['amount'] ?? 0), 2);
                if ($employee) {
                    $this->saveAccount($employee, $row, $hr);
                }
                $error = match (true) {
                    ! $employee                 => 'el colaborador no es de la empresa',
                    $amount <= 0                => null, // sin monto no se paga: no se le exige nada
                    isset($waiting[$employee->id]) => "{$employee->full_name} ya está en un corte por generar",
                    default                     => $this->payError($employee, $period, $concept, withAccount: $cut),
                };
                if ($error) {
                    $errors["rows.{$i}.employee_id"] = mb_strtoupper(mb_substr($error, 0, 1)) . mb_substr($error, 1) . '.';
                } elseif ($amount > 0 || ! $cut) {
                    $amounts[] = ['employee_id' => $employee->id, 'amount' => $amount]; // el 0 del borrador también se recuerda
                }
            }
            if ($errors) {
                throw ValidationException::withMessages($errors); // nada se guarda: ni montos ni cuentas
            }
            if (! $amounts) {
                throw ValidationException::withMessages(['rows' => 'Ningún colaborador tiene monto: no hay nada que cortar.']);
            }
            $sheet->rows()->delete();
            $sheet->rows()->createMany($amounts);
            $sheet->update(['version' => $sheet->version + 1, 'saved_by' => $hr->id] + ($cut ? ['status' => 'cut', 'cut_by' => $hr->id, 'cut_at' => now()] : []));

            return $sheet;
        });
        $this->audit->log($cut ? 'payroll.sheet_cut' : 'payroll.sheet_saved', $sheet, $this->meta($sheet));

        return $sheet;
    }

    /** Vuelve a borrador un corte que aún no generó pagos; si ya había otro borrador, se juntan */
    public function reopen(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']], [], ['reason' => 'el motivo']);
        $sheet = DB::transaction(function () use ($id, $request) {
            $sheet = $this->waiting($id);
            $draft = PayrollSheet::of($sheet->period, $sheet->concept)->where('status', 'draft')->lockForUpdate()->first();
            if ($draft) {
                $draft->rows()->whereNotIn('employee_id', $sheet->rows()->pluck('employee_id'))->update(['payroll_sheet_id' => $sheet->id]);
                $draft->delete();
            }
            $sheet->update(['status' => 'draft', 'cut_by' => null, 'cut_at' => null, 'saved_by' => $request->user()->id,
                'version' => max($sheet->version, $draft?->version ?? 0) + 1]);

            return $sheet;
        });
        $this->audit->log('payroll.sheet_reopened', $sheet, $this->meta($sheet) + ['reason' => $data['reason']]);

        return back()->with('success', "Corte N.º {$sheet->number} reabierto: corrige y vuelve a cortar.");
    }

    /** Una orden PL-… por colaborador con el monto exacto del corte. Todo o nada */
    public function generate(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate(['due_date' => ['nullable', 'date']], [], ['due_date' => 'la fecha de pago']);
        $tenant = app(TenantContext::class)->getOrNull();
        abort_unless($tenant, 422, 'Elige una empresa.');
        $hr = $request->user();
        $sheet = DB::transaction(function () use ($id, $tenant, $hr, $data) {
            $sheet = $this->waiting($id);
            $rows = $sheet->rows()->with(['employee.profile', 'employee.primaryBranch', 'employee.assignedBranch'])->orderBy('id')->get();
            // Entre el corte y la generación pudo cambiar su cuenta, su estado o ya tener el pago
            $errors = $rows->map(fn ($r) => $r->employee ? $this->payError($r->employee, $sheet->period, $sheet->concept, withAccount: true) : 'un colaborador del corte ya no existe')->filter();
            if ($errors->isNotEmpty()) {
                throw ValidationException::withMessages(['sheet' => $errors->take(20)->map(fn ($e) => mb_strtoupper(mb_substr($e, 0, 1)) . mb_substr($e, 1) . '.')->implode("\n")]);
            }
            foreach ($rows as $row) {
                $payment = $this->issuer->issue($tenant, $row->employee, (float) $row->amount, $sheet->period, $sheet->concept, $data['due_date'] ?? now(tenant_timezone())->toDateString(), $hr, schedule: false);
                $row->update(['requisition_id' => $payment->id]);
            }
            $sheet->update(['status' => 'generated', 'generated_by' => $hr->id, 'generated_at' => now()]);

            return $sheet;
        });
        $meta = $this->meta($sheet);
        $this->audit->log('payroll.generated', $sheet, $meta);

        return back()->with('success', "{$meta['rows']} pagos de " . Requisition::PAYROLL_CONCEPTS[$sheet->concept] . ' generados por S/ ' . number_format($meta['total'], 2) . '. Marca a quiénes pagar y programa el pago.');
    }

    /** Corte cerrado sin pagos todavía, bloqueado mientras dura la operación */
    private function waiting(int $id): PayrollSheet
    {
        $sheet = PayrollSheet::lockForUpdate()->findOrFail($id);
        abort_if($sheet->status !== 'cut', 422, $sheet->status === 'generated' ? 'Los pagos de este corte ya se generaron.' : 'Esta planilla aún no tiene corte.');

        return $sheet;
    }

    private function meta(PayrollSheet $sheet): array
    {
        return ['period' => $sheet->period, 'concept' => $sheet->concept, 'number' => $sheet->number, 'rows' => $sheet->rows()->count(), 'total' => round((float) $sheet->rows()->sum('amount'), 2)];
    }

    /** Por qué no se le puede pagar, o null si se puede */
    private function payError(User $employee, string $period, string $concept, bool $withAccount): ?string
    {
        return match (true) {
            $concept !== 'LIQUIDACION' && $employee->status !== 'active' => "{$employee->full_name} no está activo",
            $this->issuer->exists($employee, $period, $concept)          => "{$employee->full_name} ya tiene este pago en el periodo",
            $withAccount                                                 => $this->issuer->accountError($employee, $concept),
            default                                                      => null,
        };
    }

    /** Banco, cuenta o CCI editados en la grilla al legajo; en blanco no pisan lo guardado (misma regla que la ficha) */
    private function saveAccount(User $employee, array $row, User $hr): void
    {
        $changes = array_filter([
            'bank_name'           => trim((string) ($row['bank_name'] ?? '')) ?: null,
            'bank_account_number' => preg_replace('/\D/', '', (string) ($row['bank_account_number'] ?? '')) ?: null,
            'interbank_code'      => preg_replace('/\D/', '', (string) ($row['interbank_code'] ?? '')) ?: null,
        ]);
        if (! $changes) {
            return;
        }
        $profile = EmployeeProfile::firstOrNew(['user_id' => $employee->id]);
        $profile->fill($changes + ['tenant_id' => $employee->tenant_id]);
        if ($profile->isDirty(array_keys($changes))) {
            $profile->fill([
                // Para depositar basta banco y cuenta: sin AFP u ONP en el legajo la cuenta que escribe RR. HH. igual vale
                'payment_info_status' => $profile->bank_name && $profile->bank_account_number ? 'verified' : 'incomplete',
                'payment_info_updated_at' => now(), 'payment_verified_by' => $hr->id, 'payment_verified_at' => now(),
            ]);
            $this->audit->saveWithAudit('profile.updated_by_hr', $profile, ['name' => $employee->full_name, 'source' => 'planilla de pagos']);
        }
        $employee->setRelation('profile', $profile);
    }
}
