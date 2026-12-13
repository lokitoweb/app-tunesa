<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Concepto de caja chica: se crea la primera vez que se usa y luego se elige de la lista, sin duplicados */
class PettyCashConcept extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'name'];

    /** Mismo nombre aunque cambien mayúsculas o espacios */
    public static function normalize(string $name): string
    {
        return mb_strtoupper(preg_replace('/\s+/', ' ', trim($name)));
    }

    /** El del maestro (o uno nuevo) para ese nombre */
    public static function remember(string $name): string
    {
        return static::firstOrCreate(['name' => static::normalize($name)])->name;
    }
}
