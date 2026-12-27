<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Hoja de planilla de un periodo y concepto (informe de pruebas Esolutionsnet, HAL-02): se prepara y se guarda como
 * borrador, se corta (queda cerrada) y con lo cortado se generan los pagos. Lo que cambie después va al siguiente corte.
 * Solo guarda montos: la cuenta vive en el legajo.
 */
class PayrollSheet extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'period', 'concept', 'number', 'status', 'version', 'saved_by', 'cut_by', 'cut_at', 'generated_by', 'generated_at'];

    protected $casts = ['cut_at' => 'datetime', 'generated_at' => 'datetime'];

    public function rows(): HasMany
    {
        return $this->hasMany(PayrollSheetRow::class);
    }

    public function saver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saved_by')->withoutGlobalScopes();
    }

    public function cutter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cut_by')->withoutGlobalScopes();
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by')->withoutGlobalScopes();
    }

    public function scopeOf(Builder $query, string $period, string $concept): void
    {
        $query->where('period', $period)->where('concept', $concept);
    }

    /** Borrador del periodo y concepto, o uno nuevo con el siguiente N.º de corte. Llamar dentro de una transacción */
    public static function draftFor(string $period, string $concept): self
    {
        return static::of($period, $concept)->where('status', 'draft')->lockForUpdate()->first()
            ?? static::create(['period' => $period, 'concept' => $concept, 'status' => 'draft', 'version' => 0,
                'number' => (int) static::of($period, $concept)->max('number') + 1]);
    }

    /** Colaboradores ya cortados que aún esperan la generación de su pago */
    public static function cutEmployees(string $period, string $concept): Builder
    {
        return PayrollSheetRow::whereIn('payroll_sheet_id', static::of($period, $concept)->where('status', 'cut')->select('id'))->select('employee_id');
    }
}
