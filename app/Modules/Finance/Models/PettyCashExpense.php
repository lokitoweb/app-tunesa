<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Finance\Models\Concerns\Reconcilable;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Movimiento de caja chica con recibo correlativo por empresa (Fcaja_chica): ingreso (reposición) o egreso
 * (gasto) de una agencia. description es la glosa y category el concepto (maestro PettyCashConcept).
 */
class PettyCashExpense extends Model
{
    use BelongsToTenant, SoftDeletes, Reconcilable;

    /** Conciliado con el banco, esto ya no se cambia (Reconcilable) */
    private const RECONCILED = ['amount', 'currency', 'movement', 'payment_method', 'date'];

    /** Informe Esolutionsnet 3.1; RECIBO y SIN COMPROBANTE quedan por los registros de antes */
    public const DOCUMENT_TYPES = ['R.E.', 'BOLETA', 'FACTURA', 'NOTA DE PEDIDO', 'TICKET', 'RECIBO HONORARIOS', 'RECIBO', 'OTROS', 'SIN COMPROBANTE'];

    /** Sin sustento: se guarda sin comprobante formal (movilidad, gastos menores) */
    public const NO_SUPPORT = 'SIN COMPROBANTE';

    public const CASH_BOXES = ['CAJA EFECTIVO', 'CAJA PASAJES', 'CAJA ENCOMIENDAS', 'CAJA TOURS'];

    public const MOVEMENTS = ['INGRESO', 'EGRESO'];

    public const EXPENSE_TYPES = ['GASTO VENTAS', 'GASTOS OPERATIVOS', 'GASTO FINANCIERO', 'GASTOS ADMINISTRATIVOS', 'OTROS GASTOS', 'INGRESO POR VENTAS'];

    public const PAYMENT_METHODS = ['EFECTIVO', 'YAPE', 'TRANSFERENCIA', 'TARJETA'];

    public const BENEFICIARY_TYPES = ['COLABORADOR', 'TERCERO'];

    protected $fillable = [
        'tenant_id', 'receipt_number', 'date', 'description', 'category', 'beneficiary', 'document_type', 'document_number',
        'ruc', 'amount', 'cash_box', 'voucher_path', 'created_by',
        'branch_id', 'movement', 'expense_type', 'payment_method', 'beneficiary_type', 'employee_id', 'authorized_by_id', 'currency',
        'responsible_id', 'responsible_name', 'billed_tenant_id', 'petty_cash_batch_id', 'review_status', 'vehicle_id',
    ];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2'];

    /** Solo lo autorizado cuenta en saldos, totales y reportes (lo importado espera a su responsable) */
    public function scopeCounted(\Illuminate\Database\Eloquent\Builder $query): void
    {
        $query->where('review_status', 'authorized');
    }

    /** Importación de la que vino; null = registrado a mano */
    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PettyCashBatch::class, 'petty_cash_batch_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Colaborador responsable del gasto (distinto del proveedor o beneficiario) */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    /** Empresa a cuyo nombre se facturó */
    public function billedTenant(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\Core\Models\Tenant::class, 'billed_tenant_id');
    }

    public function authorizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by_id');
    }

    /** Saldo en SQL: ingresos suman, egresos restan */
    public static function balanceSql(): string
    {
        return "SUM(CASE WHEN movement = 'INGRESO' THEN amount ELSE -amount END)";
    }
}
