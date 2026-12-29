<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Movimiento del extracto de una cuenta de la empresa (Conciliación bancaria) */
class BankStatementLine extends Model
{
    use BelongsToTenant;

    public const STATUSES = ['pending' => 'Por conciliar', 'matched' => 'Conciliado', 'explained' => 'Justificado'];

    /** Movimientos que no tienen pago en el sistema */
    public const REASONS = [
        'commission' => 'Comisión, ITF o portes', 'own_transfer' => 'Transferencia entre cuentas propias', 'cash' => 'Retiro o depósito de efectivo',
        'income' => 'Ingreso de clientes o ventas', 'tax' => 'Impuestos o detracciones', 'loan' => 'Préstamo o financiamiento', 'other' => 'Otro',
    ];

    protected $fillable = [
        'tenant_id', 'company_bank_account_id', 'date', 'description', 'operation_number', 'amount', 'fingerprint', 'status', 'reason', 'notes',
        'is_automatic', 'file_name', 'imported_by', 'resolved_by', 'resolved_at',
    ];

    protected $casts = ['date' => 'date', 'amount' => 'decimal:2', 'is_automatic' => 'boolean', 'resolved_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(CompanyBankAccount::class, 'company_bank_account_id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(BankMatch::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by')->withoutGlobalScopes();
    }
}
