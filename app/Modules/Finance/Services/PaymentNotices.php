<?php

namespace App\Modules\Finance\Services;

use App\Modules\Core\Models\User;
use App\Modules\Finance\Models\AssetTransfer;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\PettyCashBatch;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Notifications\AssetTransferNotice;
use App\Modules\Finance\Notifications\PayrollDeposited;
use App\Modules\Finance\Notifications\PettyCashBatchNotice;
use App\Modules\Finance\Notifications\PettyCashRegistered;
use App\Modules\Finance\Notifications\RequisitionPaid;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Avisos en la campana al registrar pagos (informe Esolutionsnet 12/12/2026, sección 6). Los destinatarios
 * salen de los permisos de cada empresa (Roles y permisos), no de nombres fijos; nunca quien hizo el registro.
 * - Orden de compra/servicio: quien la pidió, quien la aprobó y logística (purchasing.manage).
 * - Pago directo PG: quien lo registró y, si aún no tiene factura, Tesorería (treasury.pay) para regularizarla.
 * - Pago de RRHH: el colaborador (además del correo con el voucher que ya recibe).
 * - Caja chica: quien administra la caja (fixed_costs.manage) y los supervisores de la agencia.
 */
class PaymentNotices
{
    public static function paid(PaymentInstallment $p, float $amount, string $operation, User $actor): void
    {
        $r = $p->requisition;
        if ($r->isPayroll()) {
            self::send(collect([$r->employee])->filter(fn ($u) => $u?->status === 'active'), new PayrollDeposited($p, $amount, $operation), $actor);

            return;
        }

        $people = collect([$r->user_id, $r->requester_id, $r->reviewed_by_id])->filter()
            ->pipe(fn ($ids) => User::withoutGlobalScopes()->whereIn('id', $ids)->where('status', 'active')->get());
        $people = $people->merge(match (true) {
            $r->is_direct_payment || $r->payment_kind => $r->invoice_path ? collect() : self::holders($r->tenant_id, 'treasury.pay'),
            default                      => self::holders($r->tenant_id, 'purchasing.manage'),
        });
        self::send($people, new RequisitionPaid($p, $amount, $operation), $actor);
    }

    public static function pettyCash(PettyCashExpense $e, User $actor): void
    {
        $supervisors = $e->branch_id
            ? User::withoutGlobalScopes()->whereIn('id', DB::table('branch_supervisors')->where('branch_id', $e->branch_id)->select('user_id'))->where('status', 'active')->get()
            : collect();
        self::send(self::holders($e->tenant_id, 'fixed_costs.manage')->merge($supervisors), new PettyCashRegistered($e->loadMissing(['branch', 'authorizer'])), $actor);
    }

    /** Importación de caja chica: por autorizar, a los responsables de su área; ya revisada, a quien la importó */
    public static function pettyCashBatch(PettyCashBatch $b, User $actor): void
    {
        $people = $b->status === 'pending' ? PettyCashBatch::approversFor($b->department_id) : collect([$b->creator])->filter(fn ($u) => $u?->status === 'active');
        self::send($people, new PettyCashBatchNotice($b->loadMissing(['department', 'branch'])), $actor);
    }

    /** Traslado de activo: en camino, a su nuevo responsable y a los supervisores del destino; al cerrarse, también a quien lo envió */
    public static function assetTransfer(AssetTransfer $t, User $actor): void
    {
        $ids = DB::table('branch_supervisors')->where('branch_id', $t->to_branch_id)->pluck('user_id')->push($t->employee_id)
            ->when($t->status !== 'pending', fn ($c) => $t->status === 'received' ? collect([$t->sent_by, $t->employee_id]) : $c->push($t->sent_by));
        self::send(User::withoutGlobalScopes()->whereNull('deleted_at')->whereIn('id', $ids->filter())->where('status', 'active')->get(), new AssetTransferNotice($t->loadMissing(['asset', 'from', 'to'])), $actor);
    }

    /** Personal activo de la empresa con ese permiso (según sus roles) */
    private static function holders(int $tenantId, string $permission): Collection
    {
        return User::withoutGlobalScopes()->whereNull('deleted_at')->where('tenant_id', $tenantId)->where('status', 'active')
            ->where('role', '!=', 'employee')->get()->filter(fn (User $u) => $u->hasPermission($permission))->values();
    }

    private static function send(Collection $people, $notification, User $actor): void
    {
        $people->filter()->unique('id')->reject(fn (User $u) => $u->id === $actor->id)
            ->each(fn (User $u) => rescue(fn () => $u->notify(clone $notification), report: true));
    }
}
