<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\BankMatch;
use App\Modules\Finance\Models\BankStatementLine;
use App\Modules\Finance\Models\CompanyBankAccount;
use App\Modules\Finance\Models\FixedCost;
use App\Modules\Finance\Models\PaymentCancellation;
use App\Modules\Finance\Models\PettyCashExpense;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Conciliación bancaria: cruza el extracto de una cuenta con lo que el sistema registró como pagado desde ella
 * (pagos de Tesorería, con honorarios, seguros y planilla; y costos fijos pagados sin pasar por Tesorería). La caja
 * chica por Yape, tarjeta o transferencia no dice de qué cuenta salió: se ofrece para conciliar a mano.
 *
 * Lo automático no adivina: solo une por n.º de operación o cuando hay un único pago y un único movimiento por ese monto.
 */
class BankReconciliation
{
    /** Días de diferencia admitidos entre el banco y la fecha registrada (feriados, fines de semana) */
    private const DAYS = 5;

    /** Guarda lo nuevo del extracto; lo ya importado se omite. Devuelve cuántos entraron. */
    public function import(CompanyBankAccount $account, array $rows, string $file, int $userId): int
    {
        $seen = [];
        $lines = array_map(function (array $r) use ($account, $file, $userId, &$seen) {
            $key = implode('|', [$r['date'], number_format($r['amount'], 2, '.', ''), $r['operation_number'], $r['description']]);
            // Dos comisiones iguales el mismo día son dos movimientos: cuenta también cuál es dentro del archivo
            // ponytail: si un extracto se corta a mitad de un día con movimientos idénticos, el repetido se omite; se resuelve bajando el día completo
            $seen[$key] = ($seen[$key] ?? 0) + 1;

            return $r + ['tenant_id' => $account->tenant_id, 'company_bank_account_id' => $account->id, 'fingerprint' => sha1("{$key}|{$seen[$key]}"),
                'file_name' => $file, 'imported_by' => $userId, 'created_at' => now(), 'updated_at' => now()];
        }, $rows);

        return DB::transaction(fn () => array_sum(array_map(fn ($chunk) => BankStatementLine::query()->insertOrIgnore($chunk), array_chunk($lines, 500))));
    }

    /** Une lo que calza sin dudas. Devuelve cuántos movimientos quedaron conciliados. */
    public function auto(CompanyBankAccount $account, ?int $userId): int
    {
        return DB::transaction(function () use ($account, $userId) {
            $lines = BankStatementLine::where('company_bank_account_id', $account->id)->where('status', 'pending')->where('amount', '<', 0)
                ->orderBy('date')->orderBy('id')->lockForUpdate()->get();
            if ($lines->isEmpty()) {
                return 0;
            }
            $free = $this->ofAccount($account, $lines->first()->date->copy()->subDays(self::DAYS), $lines->last()->date->copy()->addDays(self::DAYS))->keyBy('key');
            $near = fn (BankStatementLine $l, array $p) => abs($l->date->diffInDays(Carbon::parse($p['date']))) <= self::DAYS;
            $cents = fn ($amount) => (int) round(abs((float) $amount) * 100);
            $done = 0;
            $link = function (BankStatementLine $line, Collection $payments) use (&$free, &$done, $userId) {
                $this->link($line, $payments, $userId, true);
                $free = $free->except($payments->pluck('key')->all());
                $done++;
            };

            // 1) Mismo n.º de operación: uno, o varios que suman el movimiento (una transferencia que pagó a varios)
            foreach ($lines as $line) {
                $same = $free->filter(fn ($p) => $near($line, $p) && self::sameOperation($line->operation_number, $p['operation']));
                $exact = $same->filter(fn ($p) => $cents($p['amount']) === $cents($line->amount));
                $pick = $exact->count() === 1 ? $exact : $same;
                if ($pick->isNotEmpty() && $cents($pick->sum('amount')) === $cents($line->amount)) {
                    $link($line, $pick);
                }
            }
            // 2) Sin n.º en el extracto: solo si hay un único pago y un único movimiento por ese monto en esos días
            $left = $lines->where('status', 'pending');
            foreach ($left as $line) {
                $equal = $free->filter(fn ($p) => $near($line, $p) && $cents($p['amount']) === $cents($line->amount));
                $rivals = $left->filter(fn ($o) => $o->status === 'pending' && $cents($o->amount) === $cents($line->amount) && abs($o->date->diffInDays($line->date)) <= 2 * self::DAYS);
                if (! self::operation($line->operation_number) && $equal->count() === 1 && $rivals->count() === 1) {
                    $link($line, $equal);
                }
            }

            return $done;
        });
    }

    /** Une a mano un movimiento con uno o varios pagos: la suma debe ser exacta */
    public function match(BankStatementLine $line, array $keys, int $userId): void
    {
        DB::transaction(function () use ($line, $keys, $userId) {
            $line = BankStatementLine::with('account')->lockForUpdate()->findOrFail($line->id);
            abort_unless($line->status === 'pending', 422, 'Este movimiento ya no está por conciliar. Actualiza la pantalla.');
            $payments = $this->candidates($line)->whereIn('key', $keys);
            if ($payments->count() !== count(array_unique($keys))) {
                throw ValidationException::withMessages(['payments' => 'Alguno de esos pagos ya se concilió o no corresponde a esta cuenta. Cierra y vuelve a abrir.']);
            }
            if (abs($payments->sum('amount') - abs((float) $line->amount)) >= 0.005) {
                throw ValidationException::withMessages(['payments' => 'Lo elegido debe sumar exactamente el movimiento del banco.']);
            }
            $this->link($line, $payments, $userId, false);
        });
    }

    /** Pagos sin conciliar que podrían ser este movimiento (misma dirección, ±60 días), primero los más parecidos */
    public function candidates(BankStatementLine $line): Collection
    {
        [$from, $to, $amount] = [$line->date->copy()->subDays(60), $line->date->copy()->addDays(60), abs((float) $line->amount)];
        $cash = $this->pettyCash($line->account, (float) $line->amount < 0 ? 'EGRESO' : 'INGRESO', $from, $to);

        return ((float) $line->amount < 0 ? $this->ofAccount($line->account, $from, $to)->concat($cash) : $cash)
            ->map(fn ($p) => $p + ['same_amount' => abs($p['amount'] - $amount) < 0.005, 'same_operation' => self::sameOperation($line->operation_number, $p['operation'])])
            ->sortBy(fn ($p) => [! $p['same_operation'], ! $p['same_amount'], abs($line->date->diffInDays(Carbon::parse($p['date'])))])->values();
    }

    /** Pagado desde esta cuenta y aún sin movimiento del banco */
    public function ofAccount(CompanyBankAccount $account, Carbon $from, Carbon $to): Collection
    {
        $range = [$from->toDateString(), $to->copy()->endOfDay()->toDateTimeString()];

        return $this->payments(PaymentCancellation::query()->unreconciled()->where('company_bank_account_id', $account->id)->whereBetween('paid_at', $range))
            // La cuota enviada a Tesorería ya cuenta con su pago PG
            ->concat($this->fixedCosts(FixedCost::query()->unreconciled()->where('company_bank_account_id', $account->id)->whereDoesntHave('payment')->whereBetween('paid_at', $range)))
            ->sortBy('date')->values();
    }

    private function pettyCash(CompanyBankAccount $account, string $movement, Carbon $from, Carbon $to): Collection
    {
        return $this->expenses(PettyCashExpense::query()->unreconciled()->counted()->where('movement', $movement)->where('payment_method', '!=', 'EFECTIVO')
            ->where('currency', $account->currency)->whereBetween('date', [$from->toDateString(), $to->copy()->endOfDay()->toDateTimeString()]));
    }

    private function link(BankStatementLine $line, Collection $payments, ?int $userId, bool $automatic): void
    {
        foreach ($payments as $p) {
            $line->matches()->create(['tenant_id' => $line->tenant_id, 'payment_type' => $p['type'], 'payment_id' => $p['id']]);
        }
        $line->update(['status' => 'matched', 'is_automatic' => $automatic, 'reason' => null, 'notes' => null, 'resolved_by' => $userId, 'resolved_at' => now()]);
    }

    /**
     * Lo conciliado de cada movimiento, para mostrarlo.
     *
     * @return Collection<int, Collection> id del movimiento => pagos
     */
    public function matched(Collection $lines): Collection
    {
        $matches = BankMatch::whereIn('bank_statement_line_id', $lines->pluck('id'))->get();
        $ids = fn (string $type) => $matches->where('payment_type', $type)->pluck('payment_id');
        $payments = $this->payments(PaymentCancellation::whereKey($ids('payment')))->concat($this->fixedCosts(FixedCost::whereKey($ids('fixed_cost'))))
            ->concat($this->expenses(PettyCashExpense::whereKey($ids('petty_cash'))))->keyBy('key');

        return $matches->groupBy('bank_statement_line_id')->map(fn ($rows) => $rows->map(fn ($m) => $payments["{$m->payment_type}:{$m->payment_id}"] ?? null)->filter()->values());
    }

    private function payments(Builder $query): Collection
    {
        return $query->with(['installment.requisition.supplier', 'installment.requisition.employee'])->get()->toBase()->map(fn (PaymentCancellation $c) => self::present(
            'payment', $c->id, $c->paid_at, $c->amount, $c->operation_number, $c->installment?->requisition?->orderNumber() ?? 'Pago',
            $c->installment?->requisition?->supplier?->name ?? $c->installment?->requisition?->employee?->full_name, $c->installment?->requisition?->detail));
    }

    private function fixedCosts(Builder $query): Collection
    {
        return $query->with('supplier')->get()->toBase()->map(fn (FixedCost $c) => self::present('fixed_cost', $c->id, $c->paid_at, $c->amount, $c->operation_number,
            "Costo fijo · cuota {$c->installment}", $c->supplier?->name ?? $c->supplier_name, $c->detail));
    }

    private function expenses(Builder $query): Collection
    {
        return $query->get()->toBase()->map(fn (PettyCashExpense $e) => self::present('petty_cash', $e->id, $e->date, $e->amount, null,
            'Caja chica · recibo ' . str_pad((string) $e->receipt_number, 5, '0', STR_PAD_LEFT), $e->beneficiary, $e->description));
    }

    private static function present(string $type, int $id, $date, $amount, ?string $operation, string $document, ?string $payee, ?string $detail): array
    {
        return ['key' => "{$type}:{$id}", 'type' => $type, 'id' => $id, 'date' => $date->toDateString(), 'amount' => round((float) $amount, 2),
            'operation' => $operation, 'document' => $document, 'payee' => $payee, 'detail' => $detail];
    }

    /** Solo los dígitos, sin ceros a la izquierda: «00123456» = «123456» */
    private static function operation(?string $value): string
    {
        return ltrim(preg_replace('/\D/', '', (string) $value), '0');
    }

    /** Igual, o uno termina en el otro (los bancos anteponen fecha u oficina); con menos de 5 dígitos solo si es igual */
    private static function sameOperation(?string $a, ?string $b): bool
    {
        [$a, $b] = [self::operation($a), self::operation($b)];

        return $a !== '' && $b !== '' && ($a === $b || (min(strlen($a), strlen($b)) >= 5 && (str_ends_with($a, $b) || str_ends_with($b, $a))));
    }
}
