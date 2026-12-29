<?php

namespace App\Modules\Finance\Models\Concerns;

use App\Modules\Finance\Models\BankMatch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pago que se concilia con el banco. Conciliado, lo que hizo calzar (RECONCILED: monto, cuenta, fecha…) no se cambia
 * ni se borra hasta liberar el movimiento: así la conciliación siempre dice la verdad.
 */
trait Reconcilable
{
    public static function bootReconcilable(): void
    {
        static::updating(fn (self $m) => $m->isDirty(self::RECONCILED) ? $m->abortIfReconciled() : null);
        static::deleting(fn (self $m) => $m->abortIfReconciled());
    }

    public static function reconciliationType(): string
    {
        return array_search(self::class, BankMatch::TYPES, true);
    }

    /** Aún sin movimiento del banco */
    public function scopeUnreconciled(Builder $query): void
    {
        $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('bank_matches')->where('payment_type', self::reconciliationType())
            ->whereColumn('payment_id', $this->qualifyColumn('id')));
    }

    private function abortIfReconciled(): void
    {
        abort_if(BankMatch::withoutGlobalScopes()->where('payment_type', self::reconciliationType())->where('payment_id', $this->getKey())->exists(),
            422, 'Este pago ya está conciliado con el banco. Libéralo en Conciliación bancaria para corregirlo.');
    }
}
