<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Rules\SafeUpload;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Support\SpreadsheetRows;
use App\Modules\Finance\Models\BankStatementLine;
use App\Modules\Finance\Models\CompanyBankAccount;
use App\Modules\Finance\Services\BankReconciliation;
use App\Modules\Finance\Services\BankStatementImport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Conciliación bancaria por cuenta y mes. La ve quien ve Tesorería; concilia quien tiene bank.reconcile. */
class BankReconciliationWebController extends Controller
{
    public function __construct(private readonly BankReconciliation $bank, private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $accounts = CompanyBankAccount::orderByDesc('is_active')->orderBy('bank')->get();
        $account = $accounts->firstWhere('id', (int) $request->query('account')) ?? $accounts->first();
        [$from, $to] = $this->month($request);
        $status = array_key_exists((string) $request->query('status'), BankStatementLine::STATUSES) ? $request->query('status') : null;
        $pending = BankStatementLine::where('status', 'pending')->selectRaw('company_bank_account_id, count(*) as n')->groupBy('company_bank_account_id')->toBase()->pluck('n', 'company_bank_account_id');

        $lines = $account ? $this->lines($account, $from, $to)->when($status, fn ($q) => $q->where('status', $status))
            ->with('resolver')->orderBy('date')->orderBy('id')->paginate(50)->withQueryString() : null;
        $matched = $lines ? $this->bank->matched($lines->getCollection()) : collect();
        $unseen = $account ? $this->bank->ofAccount($account, $from, $to) : collect();
        $totals = $account ? $this->lines($account, $from, $to)->toBase()->selectRaw('status, count(*) as n,
            sum(case when amount < 0 then -amount else 0 end) as debit, sum(case when amount > 0 then amount else 0 end) as credit')->groupBy('status')->get()->keyBy('status') : collect();

        return Inertia::render('Finance/Pages/BankReconciliation/Index', [
            'accounts' => $accounts->map(fn (CompanyBankAccount $a) => ['id' => $a->id, 'label' => $a->label(), 'active' => $a->is_active, 'pending' => (int) ($pending[$a->id] ?? 0)]),
            'account'  => $account?->only(['id', 'currency', 'is_active']),
            'lines'    => $lines?->through(fn (BankStatementLine $l) => $this->present($l) + ['payments' => $matched[$l->id] ?? []]),
            'filters'  => ['month' => $from->format('Y-m'), 'status' => $status],
            'statuses' => BankStatementLine::STATUSES,
            'reasons'  => BankStatementLine::REASONS,
            'summary'  => collect(BankStatementLine::STATUSES)->map(fn ($_, $key) => [
                'count' => (int) ($totals[$key]->n ?? 0), 'debit' => round((float) ($totals[$key]->debit ?? 0), 2), 'credit' => round((float) ($totals[$key]->credit ?? 0), 2),
            ]),
            // Pagado en el sistema que el banco aún no muestra
            'unseen'   => ['count' => $unseen->count(), 'total' => round($unseen->sum('amount'), 2), 'rows' => $unseen->take(200)->values()],
            'can'      => ['reconcile' => $request->user()->hasPermission('bank.reconcile'), 'accounts' => $request->user()->hasPermission('treasury.pay')],
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account' => ['required', Rule::exists('company_bank_accounts', 'id')->where('tenant_id', current_tenant_id_or_null())->where('is_active', true)],
            'file'    => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:5120'],
        ], ['account.exists' => 'Elige una cuenta activa.', 'file.mimes' => 'Sube el extracto en Excel (.xlsx, .xls) o CSV.', 'file.max' => 'El archivo pesa más de 5 MB.'], ['account' => 'la cuenta', 'file' => 'el archivo']);
        try {
            $read = BankStatementImport::read($request->file('file')->getRealPath());
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => 'No se pudo leer el archivo. Descárgalo otra vez del banco en Excel o CSV.']);
        }
        if (! $read || ! $read['rows'] || count($read['rows']) > BankStatementImport::MAX_ROWS) {
            throw ValidationException::withMessages(['file' => match (true) {
                ! $read         => 'No se encontraron las columnas de fecha y monto (o cargo y abono) en el archivo.',
                ! $read['rows'] => 'El archivo no tiene movimientos con fecha y monto.',
                default         => 'El archivo tiene más de ' . BankStatementImport::MAX_ROWS . ' movimientos: súbelo por partes.',
            }]);
        }
        $account = CompanyBankAccount::findOrFail($data['account']);
        $new = $this->bank->import($account, $read['rows'], Str::limit($request->file('file')->getClientOriginalName(), 150, ''), $request->user()->id);
        $matched = $this->bank->auto($account, $request->user()->id);
        $this->audit->log('bank.statement_imported', $account, ['rows' => $new, 'matched' => $matched]);

        $repeated = count($read['rows']) - $new;

        return redirect()->route('bank-reconciliation.index', ['account' => $account->id, 'month' => substr(max(array_column($read['rows'], 'date')), 0, 7)])
            ->with('success', "{$new} movimiento(s) nuevos, {$matched} conciliado(s) solos."
                . ($repeated ? " {$repeated} ya estaban y se omitieron." : '')
                . ($read['skipped'] ? ' Sin monto legible: fila(s) ' . implode(', ', array_slice($read['skipped'], 0, 10)) . '.' : ''));
    }

    public function auto(Request $request, int $account): RedirectResponse
    {
        $account = CompanyBankAccount::findOrFail($account);
        $matched = $this->bank->auto($account, $request->user()->id);
        if ($matched) {
            $this->audit->log('bank.auto_matched', $account, ['matched' => $matched]);
        }

        return back()->with('success', $matched ? "{$matched} movimiento(s) conciliados." : 'No hubo coincidencias nuevas seguras: revisa los pendientes a mano.');
    }

    public function candidates(int $id): JsonResponse
    {
        return response()->json($this->bank->candidates(BankStatementLine::with('account')->findOrFail($id))->take(300)->values());
    }

    public function match(Request $request, int $id): RedirectResponse
    {
        $line = BankStatementLine::findOrFail($id);
        $data = $request->validate(['payments' => ['required', 'array', 'min:1', 'max:300'], 'payments.*' => ['string', 'max:40', 'distinct']], ['payments.required' => 'Elige al menos un pago.']);
        $this->bank->match($line, $data['payments'], $request->user()->id);
        $this->audit->log('bank.line_matched', $line, ['amount' => (float) $line->amount, 'operation' => $line->operation_number]);

        return back()->with('success', 'Movimiento conciliado.');
    }

    /** Movimientos sin pago en el sistema (comisiones, ingresos, transferencias propias): se justifican, uno o varios */
    public function explain(Request $request): RedirectResponse
    {
        $data = $request->validate($this->ids() + [
            'reason' => ['required', Rule::in(array_keys(BankStatementLine::REASONS))],
            'notes'  => ['required_if:reason,other', 'nullable', 'string', 'max:255'],
        ], ['ids.required' => 'Marca al menos un movimiento.', 'notes.required_if' => 'Explica de qué se trata.'], ['reason' => 'el motivo', 'notes' => 'el detalle']);
        $n = $this->selected($data['ids'])->update(['status' => 'explained', 'reason' => $data['reason'], 'notes' => $data['notes'] ?? null, 'is_automatic' => false,
            'resolved_by' => $request->user()->id, 'resolved_at' => now()]);
        abort_unless($n, 422, 'Esos movimientos ya no están por conciliar. Actualiza la pantalla.');
        $this->audit->log('bank.lines_explained', null, ['rows' => $n, 'reason' => BankStatementLine::REASONS[$data['reason']]]);

        return back()->with('success', "{$n} movimiento(s) justificados.");
    }

    /** Vuelve a «Por conciliar» */
    public function release(int $id): RedirectResponse
    {
        DB::transaction(function () use ($id) {
            $line = BankStatementLine::lockForUpdate()->findOrFail($id);
            $line->matches()->delete();
            $line->update(['status' => 'pending', 'reason' => null, 'notes' => null, 'is_automatic' => false, 'resolved_by' => null, 'resolved_at' => null]);
            $this->audit->log('bank.line_released', $line, ['amount' => (float) $line->amount, 'operation' => $line->operation_number]);
        });

        return back()->with('success', 'Movimiento liberado: vuelve a estar por conciliar.');
    }

    /** Quita lo importado por error (otra cuenta, otro archivo): solo lo que sigue por conciliar */
    public function destroy(Request $request): RedirectResponse
    {
        $ids = $request->validate($this->ids(), ['ids.required' => 'Marca al menos un movimiento.'])['ids'];
        $n = $this->selected($ids)->delete();
        $this->audit->log('bank.lines_deleted', null, ['rows' => $n]);

        return back()->with('success', "{$n} movimiento(s) quitados.");
    }

    public function export(Request $request): BinaryFileResponse
    {
        $account = CompanyBankAccount::findOrFail((int) $request->query('account'));
        [$from, $to] = $this->month($request);
        $lines = $this->lines($account, $from, $to)->with('resolver')->orderBy('date')->orderBy('id')->get();
        $matched = $this->bank->matched($lines);
        $rows = $lines->map(fn (BankStatementLine $l) => [
            $l->date->format('d/m/Y'), $l->description, $l->operation_number, (float) $l->amount, BankStatementLine::STATUSES[$l->status],
            collect($matched[$l->id] ?? [])->map(fn ($p) => trim("{$p['document']} · {$p['payee']}", ' ·'))->implode('; ') ?: (BankStatementLine::REASONS[$l->reason] ?? null), $l->notes, $l->resolver?->full_name,
        ])->concat($this->bank->ofAccount($account, $from, $to)->map(fn ($p) => [
            Carbon::parse($p['date'])->format('d/m/Y'), trim("{$p['payee']} · {$p['detail']}", ' ·'), $p['operation'], -$p['amount'], 'Pagado en el sistema, falta en el banco', $p['document'], null, null,
        ]));
        $path = tempnam(sys_get_temp_dir(), 'conc');
        SpreadsheetRows::export($path, 'Conciliación', ['Fecha', 'Detalle', 'N.º de operación', 'Monto', 'Estado', 'Pago o motivo', 'Observación', 'Concilió'], $rows);

        return response()->download($path, "conciliacion-{$account->bank}-{$from->format('Y-m')}.xlsx")->deleteFileAfterSend();
    }

    private function ids(): array
    {
        return ['ids' => ['required', 'array', 'min:1', 'max:200'], 'ids.*' => ['integer', 'distinct']];
    }

    private function selected(array $ids): Builder
    {
        return BankStatementLine::whereKey($ids)->where('status', 'pending');
    }

    private function lines(CompanyBankAccount $account, Carbon $from, Carbon $to): Builder
    {
        return BankStatementLine::where('company_bank_account_id', $account->id)->whereBetween('date', [$from->toDateString(), $to->copy()->endOfDay()->toDateTimeString()]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function month(Request $request): array
    {
        $month = preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', (string) $request->query('month')) ? $request->query('month') : now(tenant_timezone())->format('Y-m');
        $from = Carbon::parse("{$month}-01");

        return [$from, $from->copy()->endOfMonth()];
    }

    private function present(BankStatementLine $l): array
    {
        return $l->only(['id', 'description', 'operation_number', 'status', 'notes', 'is_automatic']) + [
            'date' => $l->date->format('d/m/Y'), 'amount' => (float) $l->amount, 'reason' => BankStatementLine::REASONS[$l->reason] ?? null,
            'resolved_by' => $l->resolver?->full_name, 'resolved_at' => $l->resolved_at?->timezone(tenant_timezone())->format('d/m/Y H:i'),
        ];
    }
}
