<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Monto de un colaborador en una hoja de planilla; requisition_id es el pago que se generó */
class PayrollSheetRow extends Model
{
    public $timestamps = false;

    protected $fillable = ['payroll_sheet_id', 'employee_id', 'amount', 'requisition_id'];

    protected $casts = ['amount' => 'decimal:2'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }
}
