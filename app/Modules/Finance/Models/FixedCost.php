<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Finance\Models\Concerns\Reconcilable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/** Cuota mensual de un costo fijo; las cuotas de un mismo registro comparten batch (nlote) */
class FixedCost extends Model
{
    use BelongsToTenant, Reconcilable;

    /** Conciliado con el banco, esto ya no se cambia (Reconcilable) */
    private const RECONCILED = ['company_bank_account_id', 'amount', 'paid_at'];

    /** Clasificaciones del ERP de escritorio (Frmcostos) */
    public const CLASSIFICATIONS = ['ARRENDAMIENTO', 'LEASING', 'SEGUROS - SOAT', 'PRESTAMOS', 'ASESORIA', 'SERVICIOS', 'OTROS'];

    protected $fillable = [
        'tenant_id', 'supplier_id', 'period', 'classification', 'supplier_name', 'bank', 'account_number', 'detail', 'date',
        'amount', 'currency', 'installment', 'frequency', 'batch', 'detraction_amount', 'detraction_percent',
        'detraction_number', 'is_active', 'paid_at', 'operation_number', 'company_bank_account_id', 'branch_id',
    ];

    protected $casts = [
        'date'              => 'date',
        'paid_at'           => 'date',
        'amount'            => 'decimal:2',
        'detraction_amount' => 'decimal:2',
        'is_active'         => 'boolean',
    ];

    /** Clasificación de la lista escrita de cualquier forma («Seguros-SOAT», «préstamos»), o null */
    public static function classification(?string $value): ?string
    {
        $key = fn (?string $v) => \App\Modules\Finance\Services\PettyCashImport::key($v);

        return collect(self::CLASSIFICATIONS)->first(fn (string $c) => $key($c) === $key($value));
    }

    /**
     * Vencimientos mensuales desde la primera fecha. El día 31 vence el último día de los meses cortos y vuelve al 31.
     *
     * @return list<string>
     */
    public static function dueDates(string $first, int $installments, ?int $day = null): array
    {
        $first = Carbon::parse($first);
        $day ??= $first->day;

        return array_map(function (int $i) use ($first, $day) {
            $month = $first->copy()->startOfMonth()->addMonths($i);

            return $month->day(min($day, $month->daysInMonth))->toDateString();
        }, range(0, $installments - 1));
    }

    /** Genera las cuotas de un costo en un lote nuevo (llamar dentro de una transacción) */
    public static function issue(array $data, array $dates): int
    {
        $batch = (int) static::lockForUpdate()->max('batch') + 1;
        foreach ($dates as $i => $date) {
            static::create(['date' => $date, 'period' => substr($date, 0, 7), 'installment' => $i + 1, 'frequency' => 30, 'batch' => $batch, 'is_active' => true] + $data);
        }

        return $batch;
    }

    /**
     * Guarda en un lote nuevo cuotas ya calculadas (exportación de cuotas del ERP): cada una trae su fecha, monto, número
     * de cuota, banco, cuenta y detracción (llamar dentro de una transacción).
     *
     * @param  list<array<string, mixed>>  $installments
     */
    public static function issueInstallments(array $common, array $installments): int
    {
        $batch = (int) static::lockForUpdate()->max('batch') + 1;
        foreach ($installments as $item) {
            static::create(['period' => substr($item['date'], 0, 7), 'frequency' => 30, 'batch' => $batch, 'is_active' => true] + $item + $common);
        }

        return $batch;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Core\Models\Branch::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** Pago directo PG-… con el que se envió a Tesorería (una cuota, un pago) */
    public function payment(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Requisition::class, 'fixed_cost_id');
    }

    public function companyAccount(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }
}
