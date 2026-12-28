<?php

namespace App\Modules\Finance\Models;

use App\Modules\Core\Models\Concerns\BelongsToTenant;
use App\Modules\Core\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

/** Requerimiento de compra/servicio con su OC u OS (tblrequerimiento) */
class Requisition extends Model
{
    use BelongsToTenant, SoftDeletes;

    /** Flujo del ERP de escritorio: REQUERIMIENTO -> SOLICITUD (cotización) -> OC/OS */
    public const STAGES = [
        'requested' => ['Solicitado', 'warning'],
        'approved'  => ['Aprobado', 'info'],
        'quoting'   => ['En cotización', 'primary'],
        'ordered'   => ['Orden emitida', 'success'],
        'paid'      => ['Pagado', 'dark'],
        'rejected'  => ['Rechazado', 'danger'],
        'cancelled' => ['Anulado', 'secondary'],
    ];

    /** Conceptos de pago de RRHH (FrmRegrrhh): la CTS se deposita en la cuenta CTS del legajo */
    public const PAYROLL_CONCEPTS = [
        'HABERES'       => 'Pago de haberes',
        'GRATIFICACION' => 'Gratificación',
        'VACACIONES'    => 'Vacaciones',
        'CTS'           => 'Depósito CTS',
        'LIQUIDACION'   => 'Liquidación de beneficios sociales',
    ];

    /**
     * Requerimientos de pago: no se cotizan, ni llevan productos, ni necesitan aprobación. Al registrarlos quedan por
     * programar en Tesorería, con la autorización del pago de siempre.
     */
    public const PAYMENT_KINDS = [
        'HONORARIOS' => 'Recibo por honorarios',
        'SEGUROS'    => 'Seguros',
        'RRHH'       => 'Otros pagos de RR. HH.',
    ];

    /** Tope del Requerimiento Express (soles, exclusivo) si la empresa no fijó el suyo */
    public const EXPRESS_LIMIT = 600;

    /** Tope de la empresa (Apoderados y firmas); 0 = sin Express */
    public static function expressLimit(?\App\Modules\Core\Models\Tenant $tenant): int
    {
        return (int) data_get($tenant?->settings, 'finance.express_limit', self::EXPRESS_LIMIT);
    }

    /** Etapas en las que aún se puede editar o anular */
    public const OPEN = ['requested', 'approved', 'quoting'];

    // Catálogos del ERP de escritorio (combos de FrmReq)
    public const CLASSIFICATIONS = [
        'MERCADERÍAS', 'PRODUCTOS TERMINADOS', 'MATERIAS PRIMAS', 'ENVASES', 'MATERIALES AUXILIARES',
        'SERVICIO DE MANTENIMIENTO', 'SERVICIO DE TRANSPORTE', 'SUMINISTROS', 'REPUESTOS', 'EMBALAJES',
        'SUBPRODUCTOS', 'DESECHOS Y DESPERDICIOS',
    ];
    public const CURRENCIES = ['PEN' => 'Soles', 'USD' => 'Dólares', 'EUR' => 'Euros'];
    public const PAYMENT_TERMS = ['CONTADO', 'CREDITO'];
    public const PAYMENT_METHODS = ['TRANSFERENCIA', 'EFECTIVO', 'DEPOSITO', 'YAPE', 'TARJETA'];
    public const PRIORITIES = ['NORMAL', 'INTERMEDIO', 'ALTO'];
    public const PAYMENT_ORIGINS = ['TRANSFERENCIA', 'CAJA EFECTIVO', 'CAJA PASAJES', 'CAJA ENCOMIENDAS', 'CAJA TOURS', 'OTROS'];

    protected $fillable = [
        'tenant_id', 'series', 'number', 'code', 'year', 'is_express', 'requested_at', 'detail', 'detail_format', 'area', 'position', 'requested_by', 'user_id', 'requester_id', 'email', 'plate', 'km',
        'agency', 'site', 'delivery_place', 'classification', 'stage', 'payment_terms', 'notes', 'supplier_id',
        'purchase_order_number', 'service_order_number', 'ordered_at', 'received_at', 'invoice_number', 'invoice_path', 'invoice_date', 'vehicle_id', 'employee_id', 'payroll_period', 'payroll_concept', 'payment_origin', 'sale_type', 'priority',
        'payment_method', 'reviewed_by', 'reviewed_by_id', 'reviewed_at', 'currency', 'exchange_rate', 'amount', 'amount_payable', 'has_detraction',
        'detraction_number', 'detraction_amount', 'detraction_percent', 'detraction_reason',
        'installments', 'attachments', 'fixed_cost_id', 'discount_amount',
        'prices_include_igv', 'igv_rate', 'taxable_amount', 'igv_amount', 'is_direct_payment', 'advance_amount',
        'quote_payment_terms', 'delivery_mode', 'quote_notes', 'cash_flow_concept', 'payment_kind', 'payment_due_date',
    ];

    protected $casts = [
        'requested_at'   => 'datetime',
        'reviewed_at'    => 'datetime',
        'ordered_at'     => 'datetime',
        'received_at'    => 'datetime',
        'invoice_date'   => 'date',
        'payment_due_date' => 'date',
        'amount'         => 'decimal:2',
        'exchange_rate'  => 'decimal:4',
        'amount_payable' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'detraction_amount' => 'decimal:2',
        'has_detraction' => 'boolean',
        'is_express'     => 'boolean',
        'attachments'    => 'array',
        'detail_format'  => 'array',
        'prices_include_igv' => 'boolean',
        'igv_rate'       => 'decimal:4',
        'taxable_amount' => 'decimal:2',
        'igv_amount'     => 'decimal:2',
        'is_direct_payment' => 'boolean',
        'advance_amount' => 'decimal:2',
    ];

    /** La OC/OS queda con el representante legal del día en que se emite */
    protected static function booted(): void
    {
        static::saving(function (self $r) {
            if ($r->isDirty('ordered_at')) {
                $r->legal_signer_id = $r->ordered_at ? Signatory::legalFor($r->tenant_id ?? current_tenant_id_or_null())?->user_id : null;
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** ¿Lo registró o es quien lo pide? Nadie aprueba lo suyo */
    public function belongsToUser(User $user): bool
    {
        return in_array($user->id, [$this->user_id, $this->requester_id], true);
    }

    /** Quien lo registró y el colaborador que lo pide (una sola vez si es la misma persona) */
    public function interested(): Collection
    {
        return User::withoutGlobalScopes()->whereNull('deleted_at')->where('status', 'active')
            ->whereKey(array_filter([$this->user_id, $this->requester_id]))->get();
    }

    /**
     * Personas designadas en Apoderados y firmas para validar los requerimientos de la empresa, sin quien
     * lo pide. Vacío (nadie designado, o el único es quien lo pide): valida quien tenga el permiso.
     */
    public function designatedReviewers(): Collection
    {
        return Signatory::withoutGlobalScopes()->where('tenant_id', $this->tenant_id)->where('is_active', true)->where('can_approve', true)
            ->with('user')->get()->pluck('user')->filter()
            ->filter(fn (User $u) => $u->status === 'active' && $u->canActInTenant((int) $this->tenant_id)
                && $u->hasPermission('requisitions.approve') && ! $this->belongsToUser($u))
            ->values();
    }

    /** A quién se le avisa que hay algo por aprobar: la jefatura en el Express; si no, los designados o quien tenga el permiso */
    public function reviewersToNotify(): Collection
    {
        if ($this->is_express) {
            $registrar = User::withoutGlobalScopes()->find($this->user_id);
            $bosses = ($registrar?->primaryBranch()->first()?->supervisors()->where('users.status', 'active')->get() ?? collect())
                ->reject(fn (User $u) => $this->belongsToUser($u))->values();
            if ($bosses->isNotEmpty()) {
                return $bosses;
            }
        }
        $designated = $this->designatedReviewers();

        return $designated->isNotEmpty() ? $designated
            : User::withoutGlobalScopes()->whereNull('deleted_at')->where('tenant_id', $this->tenant_id)->where('status', 'active')
                ->where('role', '!=', 'employee')->get()
                ->filter(fn (User $u) => $u->hasPermission('requisitions.approve') && ! $this->belongsToUser($u))->values();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** Colaborador beneficiario de un pago de RRHH */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'employee_id');
    }

    /** Todos los conceptos del flujo de efectivo (config finance.cash_flow_concepts) */
    public static function cashFlowConcepts(): array
    {
        return array_merge(...array_values(config('finance.cash_flow_concepts')));
    }

    /** Actividad (operación, inversión, financiación) a la que pertenece un concepto */
    public static function cashFlowActivity(?string $concept): ?string
    {
        foreach (config('finance.cash_flow_concepts') as $activity => $concepts) {
            if (in_array($concept, $concepts, true)) {
                return $activity;
            }
        }

        return null;
    }

    public function isPayroll(): bool
    {
        return (bool) $this->payroll_concept;
    }

    /**
     * Cuenta del legajo a la que se paga (la CTS para el concepto CTS). Solo vale si RRHH la
     * verificó: el colaborador puede editarla desde la app.
     *
     * @return array{bank: ?string, number: ?string, verified: bool}
     */
    public function payrollAccount(): array
    {
        $profile = $this->employee?->profile;
        $cts = $this->payroll_concept === 'CTS';

        return [
            'bank'     => $cts ? $profile?->cts_bank_name : $profile?->bank_name,
            'number'   => $cts ? $profile?->cts_account_number : $profile?->bank_account_number,
            'cci'      => $cts ? null : $profile?->interbank_code,
            'verified' => $profile?->payment_info_status === 'verified',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    /** OC emitida que aún no llega completa al almacén; también la ya pagada (al contado se paga antes de recibir) */
    public function scopeReceivable(Builder $query): Builder
    {
        return $query->whereIn('stage', ['ordered', 'paid'])->whereNotNull('purchase_order_number')->whereNull('received_at')
            ->whereHas('items', fn ($q) => $q->where('kind', 'product'));
    }

    public function isReceivable(): bool
    {
        return in_array($this->stage, ['ordered', 'paid'], true) && $this->purchase_order_number && ! $this->received_at && $this->items->contains('kind', 'product');
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(RequisitionItem::class);
    }

    public function quoteRequests(): HasMany
    {
        return $this->hasMany(QuoteRequest::class);
    }

    public function quotations(): HasMany
    {
        return $this->hasMany(Quotation::class);
    }

    public function selectedQuotation(): HasOne
    {
        return $this->hasOne(Quotation::class)->where('is_selected', true);
    }

    /** Cuentas donde pagar al proveedor: la fijada en la cotización elegida (sisgere) o, si no, todas las suyas */
    public function supplierAccounts(): Collection
    {
        $q = $this->selectedQuotation;

        return $q?->account_number
            ? collect(["{$q->bank} {$q->account_number}"])
            : ($this->supplier?->bankAccounts->map(fn ($a) => "{$a->bank} {$a->account_number}")->values() ?? collect());
    }

    /** Cuotas por pagar ('installments' es la columna con cuántas son) */
    public function paymentInstallments(): HasMany
    {
        return $this->hasMany(PaymentInstallment::class)->orderBy('installment');
    }

    public function code(): string
    {
        // Formal (RQ-TN-SED-01-000001-2026) desde el Bloque 3; los migrados del ERP conservan RQ-000123
        return ($this->attributes['code'] ?? null) ?: sprintf('%s-%06d', $this->series ?: 'RQ', $this->number);
    }

    public function isOpen(): bool
    {
        return in_array($this->stage, self::OPEN, true);
    }

    /** Pago que Tesorería aún no programa: como nadie lo aprueba, quien lo registró todavía lo corrige, adjunta o anula */
    public function isUnscheduledPayment(): bool
    {
        return $this->payment_kind && $this->stage === 'ordered' && $this->paymentInstallments()
            ->where(fn ($q) => $q->where('status', '!=', 'pending')->orWhereNotNull('scheduled_for')->orWhere('paid_amount', '>', 0))->doesntExist();
    }

    /** Costo unitario de almacén, siempre con IGV: el de la línea de la orden (con su descuento) o, sin precios, el prorrateo del total */
    public function unitCost(RequisitionItem $item): float
    {
        if ($item->subtotal !== null && (float) $item->quantity > 0) {
            $igv = $this->prices_include_igv === false ? 1 + (float) $this->igv_rate : 1;

            return round((float) $item->subtotal * $igv / (float) $item->quantity, 4);
        }
        $all = (float) $this->items->sum('quantity');

        return $all > 0 ? round((float) $this->amount / $all, 4) : 0.0;
    }

    public function orderNumber(): ?string
    {
        // Pago de RRHH (PL de la planilla), pago directo de Tesorería (PG) o requerimiento de pago aprobado: su documento es su propio código
        return $this->purchase_order_number ?: $this->service_order_number ?: ($this->isPayroll() || $this->is_direct_payment || ($this->payment_kind && $this->ordered_at) ? $this->code() : null);
    }
}
