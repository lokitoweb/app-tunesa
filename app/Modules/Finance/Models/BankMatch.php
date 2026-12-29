<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Pago del sistema que corresponde a un movimiento del banco (un movimiento puede cubrir varios, como la planilla) */
class BankMatch extends Model
{
    use BelongsToTenant;

    /** Pagos que se concilian: tipo guardado => modelo */
    public const TYPES = ['payment' => PaymentCancellation::class, 'fixed_cost' => FixedCost::class, 'petty_cash' => PettyCashExpense::class];

    protected $fillable = ['tenant_id', 'bank_statement_line_id', 'payment_type', 'payment_id'];

    public function line(): BelongsTo
    {
        return $this->belongsTo(BankStatementLine::class, 'bank_statement_line_id');
    }
}
