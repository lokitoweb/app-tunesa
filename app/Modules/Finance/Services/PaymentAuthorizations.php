<?php

namespace App\Modules\Finance\Services;

use App\Modules\Core\Models\Scopes\TenantScope;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\Signatory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pagos que esperan la autorización de una persona en todas las empresas donde está designada (el Super Admin, en
 * todas). La misma lista y la misma regla para el panel (Autorizar pagos) y la app (Firma APP).
 */
class PaymentAuthorizations
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit) {}

    public static function pendingQuery(User $user): Builder
    {
        return PaymentInstallment::withoutGlobalScope(TenantScope::class)->whereIn('payment_installments.tenant_id', Signatory::authorizableTenantIds($user))
            ->where('status', 'pending')->whereNotNull('scheduled_for')->whereNull('authorized_at')
            ->whereHas('requisition', fn ($q) => $q->withoutGlobalScope(TenantScope::class));
    }

    /** @return Collection<int, array<string, mixed>> */
    public function pending(User $user, int $limit = 200): Collection
    {
        return self::pendingQuery($user)->with([
            'tenant:id,company_name',
            'requisition' => fn ($q) => $q->withoutGlobalScope(TenantScope::class),
            'requisition.supplier' => fn ($q) => $q->withoutGlobalScope(TenantScope::class)->select('id', 'name', 'ruc'),
            'requisition.employee' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'first_name', 'last_name', 'document_number'),
        ])->orderBy('scheduled_for')->orderBy('id')->limit($limit)->get()
            ->map(fn (PaymentInstallment $p) => [
                'id' => $p->id, 'company_id' => (int) $p->tenant_id, 'company' => $p->tenant?->company_name,
                'order' => $p->requisition->orderNumber(), 'requisition' => $p->requisition->code(), 'detail' => $p->requisition->detail,
                'supplier' => $p->requisition->supplier?->only(['name', 'ruc'])
                    ?? ($p->requisition->employee ? ['name' => $p->requisition->employee->full_name, 'ruc' => $p->requisition->employee->document_number] : null),
                'invoice' => $p->requisition->invoice_number, 'installment' => $p->installment, 'of' => $p->requisition->installments,
                'amount' => round((float) $p->amount - (float) $p->paid_amount, 2), 'currency' => $p->requisition->currency,
                'scheduled_for' => $p->scheduled_for?->toDateString(), 'due_date' => $p->due_date?->toDateString(),
            ]);
    }

    /**
     * Autoriza las cuotas, cada una dentro de su empresa (su representante legal y su bitácora). Todas o ninguna.
     *
     * @param  list<int>  $ids
     */
    public function authorize(User $user, array $ids, string $via): void
    {
        $companies = PaymentInstallment::withoutGlobalScope(TenantScope::class)->whereKey($ids)->pluck('tenant_id', 'id');
        // Lo que no es de sus empresas no existe para esta persona
        abort_if($companies->count() !== count($ids) || $companies->diff(Signatory::authorizableTenantIds($user))->isNotEmpty(), 404);

        DB::transaction(function () use ($companies, $user, $via) {
            foreach (Tenant::findMany($companies->unique()) as $tenant) {
                $this->context->runIn($tenant, function () use ($companies, $tenant, $user, $via) {
                    foreach (PaymentInstallment::with('requisition')->whereKey($companies->filter(fn ($id) => (int) $id === $tenant->id)->keys())->lockForUpdate()->get() as $p) {
                        $p->authorizeBy($user);
                        $this->audit->log('installment.authorized', $p->requisition, ['installment' => $p->installment, 'via' => $via]);
                    }
                });
            }
        });
    }
}
