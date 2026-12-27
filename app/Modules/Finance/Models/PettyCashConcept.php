<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Concepto de caja chica: se crea la primera vez que se usa y luego se elige de la lista, sin duplicados */
class PettyCashConcept extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name', 'expense_type'];

    /** Mismo nombre aunque cambien mayúsculas o espacios */
    public static function normalize(string $name): string
    {
        return mb_strtoupper(preg_replace('/\s+/', ' ', trim($name)));
    }

    /** El del maestro (o uno nuevo) para ese nombre; el tipo de gasto elegido queda para la próxima importación */
    public static function remember(string $name, ?string $expenseType = null): string
    {
        $concept = static::firstOrCreate(['name' => static::normalize($name)]);
        if ($expenseType && $concept->expense_type !== $expenseType) {
            $concept->update(['expense_type' => $expenseType]);
        }

        return $concept->name;
    }
}
