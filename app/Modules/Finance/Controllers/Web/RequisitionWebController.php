<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Rules\SafeUpload;
use App\Modules\Core\Support\PrivateFile;
use App\Modules\Finance\Models\Vehicle;
use App\Modules\Finance\Notifications\RequisitionPending;
use App\Modules\Finance\Notifications\RequisitionReviewed;
use App\Modules\Finance\Notifications\SupplierDocument;
use App\Modules\Finance\Services\FinanceDocumentPdf;
use App\Modules\Finance\Services\OrderPricing;
use App\Modules\Finance\Services\RequisitionIntake;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Finance\Models\DocumentSequence;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\Product;
use App\Modules\Finance\Models\Quotation;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\RequisitionItem;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Models\SupplierBankAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Requerimientos y compras (FrmReq del ERP de escritorio): quien solicita
 * registra el requerimiento (los productos son opcionales: logística los
 * detalla al cotizar); gerencia lo aprueba o rechaza; logística cotiza con proveedores y emite la OC u OS, que deja
 * las cuotas listas para tesorería.
 */
class RequisitionWebController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $stage  = $request->query('stage');
        $search = trim((string) $request->query('search'));
        // Desde / Hasta (sisgere FrmReq › Buscar): solo fechas válidas
        $date = fn ($k) => ($v = $request->query($k)) && \DateTime::createFromFormat('!Y-m-d', (string) $v) ? (string) $v : null;
        [$from, $to] = [$date('from'), $date('to')];
        // Informe Esolutionsnet 5.1: estado de pago, tipo (logística, Express, pago directo PG) y agencia
        $payment = in_array($request->query('payment'), ['pendiente', 'parcial', 'cancelado'], true) ? $request->query('payment') : null;
        $kind = in_array($request->query('kind'), ['normal', 'express', 'payment', 'direct'], true) ? $request->query('kind') : null;
        $agency = trim((string) $request->query('agency')) ?: null;
        $paid = fn ($q) => $q->where('paid_amount', '>', 0);

        // Vista global del Super Admin: cada fila dice de qué empresa es
        $global = $request->user()->isSuperAdmin() && ! app(TenantContext::class)->resolved();
        $requisitions = $this->visible($request)
            ->when($global, fn ($q) => $q->with('tenant:id,company_name'))
            ->with(['supplier:id,name', 'user:id,first_name,last_name', 'quotations:id,requisition_id,file_path,is_selected',
                'paymentInstallments:id,requisition_id,amount,paid_amount', 'paymentInstallments.cancellations:id,payment_installment_id,amount,paid_at,voucher_path'])
            ->withCount('items')
            ->when(array_key_exists($stage, Requisition::STAGES), fn ($q) => $q->where('stage', $stage))
            ->when($payment === 'cancelado', fn ($q) => $q->where('stage', 'paid'))
            ->when($payment === 'parcial', fn ($q) => $q->where('stage', 'ordered')->whereHas('paymentInstallments', $paid))
            ->when($payment === 'pendiente', fn ($q) => $q->where('stage', 'ordered')->whereDoesntHave('paymentInstallments', $paid))
            ->when($kind === 'direct', fn ($q) => $q->where('is_direct_payment', true))
            ->when($kind === 'express', fn ($q) => $q->where('is_express', true))
            ->when($kind === 'payment', fn ($q) => $q->whereNotNull('payment_kind'))
            ->when($kind === 'normal', fn ($q) => $q->where('is_direct_payment', false)->where('is_express', false)->whereNull('payment_kind'))
            ->when($agency, fn ($q) => $q->where('agency', $agency))
            ->when($from, fn ($q) => $q->whereDate('requested_at', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('requested_at', '<=', $to))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('detail', 'like', "%{$search}%")
                ->orWhere('requested_by', 'like', "%{$search}%")->orWhere('area', 'like', "%{$search}%")->orWhere('position', 'like', "%{$search}%")
                ->orWhere('purchase_order_number', 'like', "%{$search}%")->orWhere('service_order_number', 'like', "%{$search}%")
                ->orWhere('code', 'like', "%{$search}%")
                // Por proveedor (razón social o RUC)
                ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%")->orWhere('ruc', 'like', "%{$search}%"))
                ->when(ctype_digit($search), fn ($n) => $n->orWhere('number', (int) $search))))
            ->latest('requested_at')->latest('id')
            ->paginate(30)->withQueryString()
            ->through(fn (Requisition $r) => [
                'id'             => $r->id,
                'code'           => $r->code(),
                'requested_at'   => $r->requested_at?->format('d/m/Y'),
                'requested_by'   => $r->requested_by ?: $r->user?->full_name,
                'position'       => $r->position ?: $r->area,
                'detail'         => $r->detail,
                'classification' => $r->classification,
                'stage'          => $r->stage,
                'is_express'     => $r->is_express,
                'payment_kind'   => Requisition::PAYMENT_KINDS[$r->payment_kind] ?? null,
                'items_count'    => $r->items_count,
                'supplier'       => $r->supplier?->name,
                'order_number'   => $r->orderNumber(),
                'amount'         => $r->amount,
                'currency'       => $r->currency,
                'is_direct'      => (bool) $r->is_direct_payment,
                'company'        => $global ? $r->tenant?->company_name : null,
            ] + $this->paymentSummary($r));

        $totals = $this->visible($request)->toBase()->selectRaw('stage, count(*) as total')->groupBy('stage')->pluck('total', 'stage');

        return Inertia::render('Finance/Pages/Requisitions/Index', [
            'requisitions' => $requisitions,
            'stages'       => Requisition::STAGES,
            'totals'       => $totals,
            'filters'      => ['stage' => $stage, 'search' => $search, 'from' => $from, 'to' => $to, 'payment' => $payment, 'kind' => $kind, 'agency' => $agency],
            'agencies'     => $this->visible($request)->whereNotNull('agency')->distinct()->orderBy('agency')->limit(100)->pluck('agency'),
            'can_vouchers' => $request->user()->hasPermission('treasury.view'),
            'can_create'   => $request->user()->hasPermission('requisitions.create'),
            'company_code' => app(TenantContext::class)->getOrNull()?->code,
            'can_edit_code' => $request->user()->hasPermission('company.document_code'),
        ]);
    }

    /** Abreviatura [EMPRESA] de los correlativos: editable, única; los códigos ya emitidos no cambian */
    public function updateCompanyCode(Request $request): RedirectResponse
    {
        $tenant = app(TenantContext::class)->getOrNull();
        abort_unless($tenant, 422, 'Elige una empresa en el selector.');
        $request->merge(['code' => strtoupper(trim((string) $request->input('code')))]);
        $data = $request->validate([
            'code' => ['required', 'regex:/^[A-Z0-9]{2}$/', Rule::unique('tenants', 'code')->ignore($tenant->id)],
        ], [
            'code.regex'  => 'La abreviatura debe tener exactamente 2 letras o dígitos.',
            'code.unique' => 'Otra empresa ya usa esa abreviatura.',
        ], ['code' => 'la abreviatura']);

        $old = $tenant->code;
        Tenant::findOrFail($tenant->id)->update(['code' => $data['code']]); // saved: invalida la caché del tenant
        $tenant->code = $data['code'];
        $this->audit->log('tenant.document_code_updated', $tenant, ['from' => $old, 'to' => $data['code']]);

        return back()->with('success', "Abreviatura de la empresa: {$data['code']}.");
    }

    public function create(Request $request): Response|RedirectResponse
    {
        if (! current_tenant_id_or_null()) {
            return redirect()->route('requisitions.index')->with('error', 'Elige una empresa en el selector para registrar el requerimiento.');
        }
        $user = $request->user();

        return $this->form(new Requisition([
            'requested_at' => now(tenant_timezone()),
            'requested_by' => $user->full_name,
            'requester_id' => $user->tenant_id ? $user->id : null,
            'email'        => $user->email,
            'agency'       => ($user->primaryBranch()->first() ?? $user->assignedBranch)?->name,
            'priority'     => 'NORMAL',
            // Desde Pagos de RRHH se abre ya con el tipo elegido
            'payment_kind' => array_key_exists((string) $request->query('kind'), Requisition::PAYMENT_KINDS) ? $request->query('kind') : null,
        ]));
    }

    public function store(Request $request, RequisitionIntake $intake): RedirectResponse
    {
        abort_unless(current_tenant_id_or_null(), 422, 'Elige una empresa para registrar el requerimiento.');
        $data = $this->validated($request);
        $requisition = $intake->register($this->header($data), $request->user(), function (Requisition $r) use ($data, $request) {
            $this->syncItems($r, $data['items'] ?? []);
            if ($r->payment_kind) {
                $this->sendToTreasury($r, $request->user());
            }
        });

        return redirect()->route('requisitions.show', $requisition->id)->with('success', "Requerimiento {$requisition->code()} registrado" . ($requisition->payment_kind ? ': ya está en Tesorería, por programar.' : '.'));
    }

    public function show(Request $request, int $id): Response
    {
        $r = $this->visible($request)->with(['items.product', 'quotations.supplier:id,name,ruc', 'supplier:id,name,ruc', 'paymentInstallments.cancellations',
            'stockMovements.branch:id,name', 'stockMovements.invoice:id,series,number'])->findOrFail($id);
        $user = $request->user();

        return Inertia::render('Finance/Pages/Requisitions/Show', [
            'requisition' => [
                ...$r->only(['id', 'detail', 'detail_format', 'area', 'position', 'requested_by', 'email', 'plate', 'km', 'agency', 'site', 'delivery_place',
                    'classification', 'stage', 'priority', 'notes', 'reviewed_by', 'payment_terms', 'payment_method', 'payment_origin',
                    'currency', 'exchange_rate', 'amount', 'installments', 'purchase_order_number', 'service_order_number', 'is_express', 'is_direct_payment', 'amount_payable', 'discount_amount', 'delivery_mode', 'quote_payment_terms', 'quote_notes', 'cash_flow_concept']),
                'quote_requests' => $r->quoteRequests()->with('supplier:id,name,ruc,email')->orderBy('id')->get()->map(fn ($q) => [
                    'id' => $q->id, 'code' => $q->code, 'supplier' => $q->supplier?->name, 'has_email' => (bool) $q->supplier?->email, 'has_signed' => (bool) $q->signed_path,
                    'emailed_at' => $q->emailed_at?->timezone(tenant_timezone())->format('d/m/Y H:i'), 'supplier_id' => $q->supplier_id,
                ]),
                'payment_kind' => Requisition::PAYMENT_KINDS[$r->payment_kind] ?? null,
                'payment_due_date' => $r->payment_due_date?->format('d/m/Y'),
                'code'         => $r->code(),
                'order_number' => $r->orderNumber(),
                'advance_amount' => $r->advance_amount !== null ? (float) $r->advance_amount : null,
                'requested_at' => $r->requested_at?->format('d/m/Y'),
                'reviewed_at'  => $r->reviewed_at?->timezone(tenant_timezone())->format('d/m/Y H:i'),
                'ordered_at'   => $r->ordered_at?->timezone(tenant_timezone())->format('d/m/Y H:i'),
                'is_open'      => $r->isOpen() || $r->isUnscheduledPayment(),
                'has_attachment' => filled($r->attachments['request'] ?? null),
                // Req Aprobado por (sisgere ComboBox7: el aprobador de cada empresa): los designados para validar o, sin ellos, los apoderados cuyo rol aprueba
                'approvers'    => Signatory::where('is_active', true)->where('tenant_id', $r->tenant_id)->with('user')->get()
                    ->pipe(fn ($all) => $all->contains('can_approve', true) ? $all->where('can_approve', true) : $all->filter(fn ($s) => $s->user?->hasPermission('requisitions.approve')))
                    ->map(fn ($s) => trim(($s->user?->full_name ?? '') . ($s->position ? " · {$s->position}" : '')))->filter()->values(),
                'is_mine'      => $r->user_id === $user->id,
                'supplier'     => $r->supplier?->only(['id', 'name', 'ruc']),
                'items'        => $r->items->map(fn ($i) => [
                    'id' => $i->id, 'kind' => $i->kind, 'product' => $i->parts()[0], 'detail' => $i->parts()[1], 'unit' => $i->product?->unit, 'quantity' => (float) $i->quantity, 'justification' => $i->justification,
                    'received_quantity' => (float) $i->received_quantity,
                    'unit_price' => $i->unit_price !== null ? (float) $i->unit_price : null,
                    'discount_percent' => (float) $i->discount_percent, 'subtotal' => $i->subtotal !== null ? (float) $i->subtotal : null,
                ]),
                // Desglose de la orden (null si se emitió con el total de la cotización)
                'pricing' => $r->igv_rate !== null ? [
                    'includes_igv' => (bool) $r->prices_include_igv, 'rate' => (float) $r->igv_rate,
                    'taxable' => (float) $r->taxable_amount, 'igv' => (float) $r->igv_amount, 'total' => (float) $r->amount,
                ] : null,
                'igv_rate' => (float) config('finance.igv_rate', 0.18),
                'detraction' => $r->has_detraction ? [
                    'reason' => $r->detraction_reason ? $r->detraction_reason . ' - ' . config("finance.detraction_reasons.{$r->detraction_reason}.0") : null,
                    'percent' => $r->detraction_percent, 'amount' => $r->detraction_amount !== null ? (float) $r->detraction_amount : null,
                    'payable' => (float) $r->amount_payable, 'number' => $r->detraction_number,
                ] : null,
                // Traza: factura, recepción en almacén y pagos (cancelado / amortizado) de esta orden
                'invoice'      => ['number' => $r->invoice_number, 'date' => $r->invoice_date?->format('d/m/Y'), 'has_file' => (bool) $r->invoice_path],
                'received_at'  => $r->received_at?->timezone(tenant_timezone())->format('d/m/Y H:i'),
                'receipts'     => $r->stockMovements->groupBy(fn ($m) => implode(' · ', array_filter([$m->date->format('d/m/Y'), $m->branch?->name, $m->invoice?->document()])))->map->count(),
                'payments'     => $r->paymentInstallments->flatMap->cancellations->sortBy('paid_at')->values()->map(fn ($c) => [
                    'id' => $c->id, 'paid_at' => $c->paid_at?->format('d/m/Y'), 'amount' => (float) $c->amount, 'operation' => $c->operation_number,
                    'status' => $c->is_amortization ? 'Pago amortizado' : 'Pago cancelado', 'has_voucher' => (bool) $c->voucher_path,
                ]),
                'quotations'   => $r->quotations->sortByDesc('is_selected')->values()->map(fn (Quotation $q) => [
                    ...$q->only(['id', 'number', 'amount', 'currency', 'contact', 'phone', 'notes', 'is_selected', 'bank', 'account_number', 'item_prices', 'prices_include_igv']),
                    'exchange_rate' => $q->exchange_rate !== null ? (float) $q->exchange_rate : null,
                    'has_file'   => (bool) $q->file_path,
                    'supplier'   => $q->supplier?->only(['id', 'name', 'ruc']),
                    'quoted_at'  => $q->quoted_at?->format('d/m/Y'),
                    'expires_at' => $q->expires_at?->format('d/m/Y'),
                ]),
                // Anticipos disponibles por proveedor cotizado (para descontarlos al emitir la orden)
                'advances'     => $r->stage === 'quoting' ? $r->quotations->pluck('supplier_id')->unique()->filter()->mapWithKeys(fn ($sid) => [$sid => $this->availableAdvances($sid, null)
                    ->with('requisition:id,code,series,number,currency,detail')->get()->map(fn ($a) => [
                        'id' => $a->id, 'code' => $a->requisition->code(), 'detail' => $a->requisition->detail, 'currency' => $a->requisition->currency,
                        'amount' => (float) $a->amount, 'paid_at' => $a->paid_at?->timezone(tenant_timezone())->format('d/m/Y'),
                    ])]) : (object) [],
                'installments_list' => $r->paymentInstallments->map(fn ($p) => [
                    'installment' => $p->installment, 'due_date' => $p->due_date?->format('d/m/Y'), 'amount' => $p->amount, 'status' => $p->status,
                ]),
            ],
            'stages'      => Requisition::STAGES,
            // Con rubro: la solicitud de cotización filtra por él (sisgere MOSTRAR_proveedor_rubro)
            // Siempre los de la empresa del requerimiento, también en la vista global del Super Admin
            'suppliers'   => Supplier::where('tenant_id', $r->tenant_id)->where('is_active', true)->with('bankAccounts:id,supplier_id,bank,account_number,account_type')
                ->orderBy('name')->limit(1000)->get(['id', 'name', 'ruc', 'category']),
            'options'     => self::options(),
            'can'         => [
                'edit'     => ($r->stage === 'requested' || $r->isUnscheduledPayment()) && ($r->user_id === $user->id || $user->hasPermission('requisitions.view_all')),
                'approve'  => $this->canReview($r, $user),
                'purchase' => $user->hasPermission('purchasing.manage'),
                'items'    => $user->hasPermission('purchasing.manage') && $this->itemsEditable($r),
                'invoice'  => in_array($r->stage, ['ordered', 'paid'], true) && ! $r->isPayroll() && ($user->hasPermission('purchasing.manage') || $user->hasPermission('treasury.pay')),
                'receive'  => $r->isReceivable() && $user->hasPermission('inventory.manage'),
            ],
            // Para detallar lo que se cotiza y elegir a qué agencia lo entregan
            'products'    => $user->hasPermission('purchasing.manage') ? Product::where('tenant_id', $r->tenant_id)->orderBy('name')->limit(1000)->get(['name', 'unit']) : [],
            'addresses'   => $user->hasPermission('purchasing.manage') ? RequisitionIntake::addresses($r->tenant_id) : [],
        ]);
    }

    public function edit(Request $request, int $id): Response|RedirectResponse
    {
        $r = $this->editable($request, $id);

        return $this->form($r->load('items.product'));
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $r = $this->editable($request, $id);
        $data = $this->validated($request, $r);

        $withdrawn = $r->stage === 'ordered';

        DB::transaction(function () use ($r, $data, $request, $withdrawn) {
            if ($withdrawn) {
                $this->withdraw($r);
            }
            // De pago a compra: ya no lleva a quién ni cuándo pagar
            $clear = $r->payment_kind && empty($data['payment_kind'])
                ? array_fill_keys(['supplier_id', 'payment_due_date', 'payment_method', 'invoice_number', 'invoice_date', 'invoice_path', 'exchange_rate'], null) : [];
            $r->update($this->header($data) + $clear);
            $this->syncItems($r, $data['items'] ?? []);
            if ($r->payment_kind) {
                $this->sendToTreasury($r, $request->user());
            }
        });
        $this->audit->log('requisition.updated', $r, ['code' => $r->code()]);
        if ($withdrawn && ! $r->payment_kind) { // volvió a ser una compra: ahora sí la aprueban
            RequisitionIntake::notifyEach($r->reviewersToNotify(), new RequisitionPending($r));
        }

        return redirect()->route('requisitions.show', $r->id)->with('success', 'Requerimiento actualizado.');
    }

    /** Aprobar o rechazar (gerencia) */
    public function review(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'notes'    => ['nullable', 'required_if:decision,rejected', 'string', 'max:100'],
        ], ['notes.required_if' => 'Indica el motivo del rechazo.']);

        // Vista global del Super Admin (todas las empresas): revisa dentro de la empresa del requerimiento, como si la
        // hubiera elegido en el selector (su bitácora, sus avisos y, si es de pago, su Tesorería), sin cambiarle la vista
        if ($request->user()->isSuperAdmin() && ! app(TenantContext::class)->resolved()) {
            app(\App\Modules\Core\Middleware\SetWebTenant::class)->activate(Tenant::findOrFail($this->visible($request)->findOrFail($id)->tenant_id));
        }
        $r = $this->visible($request)->findOrFail($id);
        abort_unless($this->canReview($r, $request->user()), 403);
        DB::transaction(function () use ($r, $data, $request) {
            // Bloqueado: dos aprobaciones a la vez no crean dos pagos
            $stage = Requisition::whereKey($r->id)->lockForUpdate()->value('stage');
            // sisgere (Button41) deja aprobar un requerimiento rechazado: corrige un rechazo por error
            abort_unless($stage === 'requested' || ($stage === 'rejected' && $data['decision'] === 'approved'), 422, 'El requerimiento ya fue revisado.');

            $r->update([
                'stage' => $data['decision'], 'notes' => $data['notes'] ?? $r->notes,
                'reviewed_by' => $request->user()->full_name, 'reviewed_by_id' => $request->user()->id, 'reviewed_at' => now(),
            ]);
            if ($r->payment_kind && $data['decision'] === 'approved') {
                $this->sendToTreasury($r, $request->user());
            }
        });
        $this->audit->log("requisition.{$data['decision']}", $r, ['code' => $r->code(), 'notes' => $data['notes'] ?? null]);
        // ACEPTADO / RECHAZADO a quien lo pidió (aviso + correo por el SMTP de la empresa); un fallo de correo no revierte la revisión
        RequisitionIntake::notifyEach($r->interested(), new RequisitionReviewed($r));

        return back()->with('success', match (true) {
            $data['decision'] !== 'approved' => 'Requerimiento rechazado.',
            (bool) $r->payment_kind         => 'Requerimiento aprobado: ya está en Tesorería, por programar.',
            default                         => 'Requerimiento aprobado: ya se puede cotizar.',
        });
    }

    /** Requerimiento de pago: sin aprobación, cotización ni orden; una cuota por programar y autorizar como cualquier otra */
    private function sendToTreasury(Requisition $r, User $by): void
    {
        $r->update([
            'stage' => 'ordered', 'ordered_at' => now(), 'amount_payable' => $r->amount, 'installments' => 1,
            'payment_terms' => 'CREDITO', 'payment_origin' => 'TRANSFERENCIA',
        ] + $this->receiptAsInvoice($r));
        $r->paymentInstallments()->create([
            'tenant_id' => $r->tenant_id, 'installment' => 1, 'due_date' => $r->payment_due_date, 'amount' => $r->amount, 'status' => 'pending',
            'payment_method' => $r->payment_method, 'registered_by' => $by->full_name,
        ]);
    }

    /** El comprobante en PDF que adjuntó quien lo pidió es el sustento del pago; la factura que registró Tesorería no se toca */
    private function receiptAsInvoice(Requisition $r): array
    {
        $invoice = "finance/{$r->tenant_id}/invoices/requisition-{$r->id}.pdf";
        if ($r->invoice_path && $r->invoice_path !== $invoice) {
            return [];
        }
        $receipt = $r->attachments['request'] ?? null;
        $copied = $receipt && str_ends_with(strtolower($receipt), '.pdf') && Storage::disk(self::DISK)->copy($receipt, $invoice);

        return ['invoice_path' => $copied ? $invoice : null];
    }

    /** Retira de Tesorería un pago sin programar, para corregirlo o anularlo (dentro de una transacción) */
    private function withdraw(Requisition $r): void
    {
        // Bloqueado: si Tesorería lo programa a la vez, ya no se toca
        $r->paymentInstallments()->lockForUpdate()->get();
        abort_unless($r->isUnscheduledPayment(), 422, 'Tesorería ya programó este pago: pídeles que lo corrijan.');
        $r->paymentInstallments()->delete();
        $r->update(['stage' => 'requested', 'ordered_at' => null, 'amount_payable' => null]);
    }

    public function cancel(Request $request, int $id): RedirectResponse
    {
        $r = $this->visible($request)->findOrFail($id);
        $user = $request->user();
        abort_unless($r->isOpen() || $r->isUnscheduledPayment(), 422, 'Solo se anulan requerimientos sin orden emitida ni pago programado.');
        abort_unless($r->user_id === $user->id || $user->hasPermission('requisitions.approve') || $user->hasPermission('purchasing.manage'), 403);

        DB::transaction(function () use ($r) {
            if ($r->stage === 'ordered') {
                $this->withdraw($r);
            }
            $r->update(['stage' => 'cancelled']);
        });
        $this->audit->log('requisition.cancelled', $r, ['code' => $r->code()]);

        return back()->with('success', 'Requerimiento anulado.');
    }

    // --------------------------------------------------------------- cotizaciones y orden (logística)

    public function storeQuotation(Request $request, int $id): RedirectResponse
    {
        $r = Requisition::findOrFail($id);
        abort_unless(in_array($r->stage, ['approved', 'quoting'], true), 422, 'Solo se cotizan requerimientos aprobados.');
        $this->requireItems($r, 'supplier_id');

        $data = $request->validate([
            'supplier_id' => ['required', Rule::exists('suppliers', 'id')->where('tenant_id', $r->tenant_id)->whereNull('deleted_at')],
            'number'      => ['nullable', 'string', 'max:50'],
            'currency'    => ['required', Rule::in(array_keys(Requisition::CURRENCIES))],
            // Tipo de cambio referencial del día: obligatorio en dólares (informe Esolutionsnet 1.3)
            'exchange_rate' => ['nullable', 'required_if:currency,USD', 'numeric', 'min:0.0001', 'max:100'],
            // Precios por ítem: se registran aquí y la OC/OS los hereda sin cambiarlos (informe Esolutionsnet 1.1)
            'prices_include_igv'       => ['boolean'],
            'items'                    => ['required', 'array', 'max:100'],
            'items.*.id'               => ['required', 'integer', Rule::exists('requisition_items', 'id')->where('requisition_id', $r->id)],
            'items.*.unit_price'       => ['required', 'numeric', 'min:0', 'max:999999999'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'quoted_at'   => ['nullable', 'date'],
            'expires_at'  => ['nullable', 'date', 'after_or_equal:quoted_at'],
            'contact'     => ['nullable', 'string', 'max:50'],
            'phone'       => ['nullable', 'string', 'max:50'],
            'notes'       => ['nullable', 'string', 'max:250'],
            // Cuenta del proveedor a la que se pagará (sisgere: banco y nro_cuenta de la cotización)
            'supplier_bank_account_id' => ['nullable', Rule::exists('supplier_bank_accounts', 'id')->where('supplier_id', $request->input('supplier_id'))],
            // PDF de la cotización: obligatorio salvo en el Express (sin cotización formal)
            'file'        => [$r->is_express ? 'nullable' : 'required', 'file', 'mimes:pdf', 'max:5120', SafeUpload::pdf()],
        ], self::MESSAGES + ['file.required' => 'Adjunta el PDF de la cotización.', 'file.mimes' => 'La cotización debe ser PDF.', 'file.max' => 'El PDF pesa más de 5 MB.'],
            ['supplier_id' => 'el proveedor', 'file' => 'la cotización', 'supplier_bank_account_id' => 'la cuenta', 'exchange_rate' => 'el tipo de cambio',
                'items' => 'los precios', 'items.*.unit_price' => 'el precio unitario']);
        unset($data['file']);
        // El total de la cotización sale de sus precios (con su IGV): es el que hereda la orden
        $pricing = $this->pricing($r, $data) ?? throw ValidationException::withMessages(['items' => 'Ingresa el precio de cada ítem.']);
        $data = array_merge(collect($data)->except('items')->all(), [
            'amount'             => $pricing['total'],
            'item_prices'        => collect($pricing['items'])->map(fn ($l) => [$l[0], $l[1]])->all(),
            'prices_include_igv' => $pricing['includes_igv'],
            'exchange_rate'      => $data['currency'] === 'USD' ? $data['exchange_rate'] : null,
        ]);
        $account = isset($data['supplier_bank_account_id']) ? SupplierBankAccount::find($data['supplier_bank_account_id']) : null;
        unset($data['supplier_bank_account_id']);
        $data += ['bank' => $account?->bank, 'account_number' => $account?->account_number];

        // Express: un solo proveedor, en soles y por debajo del tope (sin cuadro comparativo)
        if ($r->is_express) {
            abort_if($r->quotations()->exists(), 422, 'El requerimiento Express se ordena con un solo proveedor.');
            if ($data['currency'] !== 'PEN' || (float) $data['amount'] >= Requisition::expressLimit($r->tenant)) {
                throw ValidationException::withMessages(['amount' => 'El Express es un gasto menor a S/ ' . Requisition::expressLimit($r->tenant) . ' en soles.']);
            }
        }

        $data['file_path'] = $request->file('file')?->store("finance/{$r->tenant_id}/quotations", self::DISK);
        $quotation = DB::transaction(function () use ($r, $data) {
            $r->update(['stage' => 'quoting']);

            return $r->quotations()->create($data + ['tenant_id' => $r->tenant_id]);
        });
        $this->audit->log('quotation.created', $r, ['code' => $r->code(), 'quotation_id' => $quotation->id]);

        return back()->with('success', 'Cotización agregada.');
    }

    /** PDF de la cotización (privado; lo ve quien ve el requerimiento) */
    public function quotationFile(Request $request, int $id, int $quotationId)
    {
        $q = $this->visible($request)->findOrFail($id)->quotations()->findOrFail($quotationId);

        return PrivateFile::response(self::DISK, $q->file_path);
    }

    /** Factura del proveedor (número, fecha y PDF): se puede registrar antes o después del pago */
    public function invoice(Request $request, int $id): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('purchasing.manage') || $request->user()->hasPermission('treasury.pay'), 403);
        $r = Requisition::findOrFail($id);
        // También después de pagar: los pagos urgentes se regularizan con la factura (informe Esolutionsnet 1.2)
        abort_unless(in_array($r->stage, ['ordered', 'paid'], true) && ! $r->isPayroll(), 422, 'La factura se registra sobre una orden emitida.');
        $data = $request->validate([
            'invoice_number' => ['required', 'string', 'max:50'],
            'invoice_date'   => ['required', 'date', 'before_or_equal:today'],
            'file'           => [$r->invoice_path ? 'nullable' : 'required', 'file', 'mimes:pdf', 'max:5120', SafeUpload::pdf()],
        ], ['file.required' => 'Adjunta el PDF de la factura.', 'file.mimes' => 'La factura debe ser PDF.', 'invoice_date.before_or_equal' => 'La fecha no puede ser futura.'],
            ['invoice_number' => 'el número de factura', 'invoice_date' => 'la fecha de la factura', 'file' => 'la factura']);

        $update = ['invoice_number' => $data['invoice_number'], 'invoice_date' => $data['invoice_date']];
        if ($request->hasFile('file')) {
            if ($r->invoice_path) {
                Storage::disk(self::DISK)->delete($r->invoice_path);
            }
            $update['invoice_path'] = $request->file('file')->store("finance/{$r->tenant_id}/invoices", self::DISK);
        }
        $r->update($update);
        $this->audit->log('requisition.invoiced', $r, ['code' => $r->code(), 'invoice' => $data['invoice_number']]);

        return back()->with('success', 'Factura registrada.');
    }

    public function invoiceFile(Request $request, int $id)
    {
        return PrivateFile::response(self::DISK, $this->visible($request)->findOrFail($id)->invoice_path);
    }

    /**
     * Adjuntar comprobante (sisgere FrmReq › Registro: imagen o PDF del sustento, tblrequerimiento.PDF_SOLI).
     * Lo sube quien pidió, quien aprueba o logística mientras el requerimiento siga abierto; reemplaza al anterior.
     */
    public function attachment(Request $request, int $id): RedirectResponse
    {
        $r = $this->visible($request)->findOrFail($id);
        $user = $request->user();
        abort_unless($r->user_id === $user->id || $this->canReview($r, $user) || $user->hasPermission('purchasing.manage'), 403);
        abort_unless($r->isOpen() || $r->isUnscheduledPayment(), 422, 'El requerimiento ya no admite cambios.');
        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120', new SafeUpload()]],
            ['file.required' => 'Elige la imagen o el PDF.', 'file.mimes' => 'El comprobante debe ser PDF o imagen (JPG, PNG).', 'file.max' => 'El archivo pesa más de 5 MB.']);

        $old = $r->attachments['request'] ?? null;
        $r->update(['attachments' => ['request' => $request->file('file')->store("finance/{$r->tenant_id}/requests", self::DISK)] + ($r->attachments ?? [])]);
        if ($old) {
            Storage::disk(self::DISK)->delete($old);
        }
        if ($r->payment_kind && $r->stage === 'ordered') {
            $r->update($this->receiptAsInvoice($r));
        }
        $this->audit->log('requisition.attached', $r, ['code' => $r->code()]);

        return back()->with('success', 'Comprobante adjuntado.');
    }

    public function attachmentFile(Request $request, int $id)
    {
        return PrivateFile::response(self::DISK, $this->visible($request)->findOrFail($id)->attachments['request'] ?? null);
    }

    /** OC/OS en PDF con la firma del representante legal */
    public function orderPdf(Request $request, int $id): HttpResponse
    {
        $r = $this->visible($request)->findOrFail($id);
        abort_unless($r->orderNumber(), 404);

        return response(FinanceDocumentPdf::order($r), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="' . $r->orderNumber() . '.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroyQuotation(int $id, int $quotationId): RedirectResponse
    {
        $r = Requisition::findOrFail($id);
        abort_unless($r->stage === 'quoting', 422, 'La orden ya fue emitida.');
        $r->quotations()->findOrFail($quotationId)->delete();
        $this->audit->log('quotation.deleted', $r, ['code' => $r->code(), 'quotation_id' => $quotationId]);

        return back()->with('success', 'Cotización eliminada.');
    }

    /** Emite la OC u OS con la cotización elegida y genera las cuotas por pagar */
    public function order(Request $request, int $id): RedirectResponse
    {
        $r = Requisition::findOrFail($id);
        abort_unless($r->stage === 'quoting', 422, 'Agrega al menos una cotización antes de emitir la orden.');

        $data = $request->validate([
            'quotation_id'   => ['required', Rule::exists('quotations', 'id')->where('requisition_id', $r->id)],
            'type'           => ['required', Rule::in(['purchase', 'service'])],
            'payment_terms'  => ['required', Rule::in(Requisition::PAYMENT_TERMS)],
            'payment_method' => ['required', Rule::in(Requisition::PAYMENT_METHODS)],
            'payment_origin' => ['required', Rule::in(Requisition::PAYMENT_ORIGINS)],
            'priority'       => ['required', Rule::in(Requisition::PRIORITIES)],
            'installments'   => ['required', 'integer', 'min:1', 'max:36'],
            'first_due_date' => ['required', 'date'],
            'interval_days'  => ['required', 'integer', 'min:1', 'max:365'],
            'cash_flow_concept' => ['nullable', Rule::in(Requisition::cashFlowConcepts())],
            // Descuento en monto sobre el total de la orden (sisgere Txtdescuento)
            'discount_amount' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'has_detraction' => ['boolean'],
            'detraction_reason' => ['nullable', 'required_if_accepted:has_detraction', Rule::in(array_keys(config('finance.detraction_reasons')))],
            // Cuotas escritas a mano (sisgere: lista de cuotas editable); vacío = cuotas iguales
            'schedule'          => ['nullable', 'array', 'max:36'],
            'schedule.*.due_date' => ['required', 'date'],
            'schedule.*.amount'   => ['required', 'numeric', 'min:0.01', 'max:999999999'],
            // Anticipos pagados del proveedor que se descuentan de esta orden (FrmReq › Aplicar anticipo)
            'advance_ids'         => ['nullable', 'array', 'max:20'],
            'advance_ids.*'       => ['integer', 'distinct'],
            // Precios por ítem (opcionales, como en sisgere): si se llena uno, van todos
            'prices_include_igv'       => ['boolean'],
            'items'                    => ['nullable', 'array', 'max:100'],
            'items.*.id'               => ['required', 'integer', Rule::exists('requisition_items', 'id')->where('requisition_id', $r->id)],
            'items.*.unit_price'       => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'items.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // Especificación de lo que llegará (HAL-12): el requerimiento pudo pedirlo con su nombre genérico
            'items.*.detail'           => ['nullable', 'string', 'max:100'],
        ], self::MESSAGES + ['detraction_reason.required_if_accepted' => 'Elige el motivo de la detracción.'], [
            'quotation_id' => 'la cotización', 'first_due_date' => 'el primer vencimiento', 'detraction_reason' => 'el motivo de detracción',
            'schedule.*.due_date' => 'el vencimiento de la cuota :position', 'schedule.*.amount' => 'el monto de la cuota :position',
        ]);

        // La OC entra al almacén; si todo es servicio no habría nada que recibir
        if ($data['type'] === 'purchase' && $r->items->isNotEmpty() && $r->items->every(fn ($i) => $i->kind === 'service')) {
            throw ValidationException::withMessages(['type' => 'Solo hay servicios: emite una orden de servicio (OS).']);
        }
        $details = collect($data['items'] ?? [])->filter(fn ($l) => array_key_exists('detail', $l))->pluck('detail', 'id')->all();
        $quotation = $r->quotations()->findOrFail($data['quotation_id']);
        // Cotización con precios (informe Esolutionsnet 1.1): la orden los hereda tal cual, sin cambiarlos
        if ($quotation->item_prices) {
            if ((float) ($data['discount_amount'] ?? 0) > 0) {
                throw ValidationException::withMessages(['discount_amount' => 'Los precios y descuentos vienen de la cotización: corrígelos ahí.']);
            }
            $data['items'] = collect($quotation->item_prices)->map(fn ($l, $id) => ['id' => (int) $id, 'unit_price' => $l[0], 'discount_percent' => $l[1]])->values()->all();
            $data['prices_include_igv'] = (bool) $quotation->prices_include_igv;
        }
        $pricing = $this->pricing($r, $data);
        // Con precios por ítem, el total de la orden sale de ellos (con su IGV); sin precios (cotizaciones de antes), de la cotización
        $total = $pricing ? $pricing['total'] : (float) $quotation->amount;
        // Descuento de la orden: antes de la detracción, como en el ERP de escritorio
        $orderDiscount = round((float) ($data['discount_amount'] ?? 0), 2);
        if ($orderDiscount >= $total) {
            throw ValidationException::withMessages(['discount_amount' => 'El descuento debe ser menor que el total de la orden (' . FinanceDocumentPdf::money($quotation->currency, $total) . ').']);
        }
        $total = round($total - $orderDiscount, 2);

        // Detracción (FrmReq): % del motivo, en soles enteros; al proveedor se le paga el neto
        $hasDetraction = (bool) ($data['has_detraction'] ?? false);
        $reason = $hasDetraction ? $data['detraction_reason'] : null;
        $percent = $reason ? (int) config("finance.detraction_reasons.{$reason}.1") : null;
        $detraction = $reason ? OrderPricing::detraction($total, $percent) : null;
        $payable = round($total - (float) $detraction, 2);

        // Anticipos: del mismo proveedor y moneda, pagados y sin aplicar; no pueden superar la deuda
        $advances = $this->availableAdvances($quotation->supplier_id, $quotation->currency)->whereIn('id', $data['advance_ids'] ?? [])->get();
        if (count($data['advance_ids'] ?? []) !== $advances->count()) {
            throw ValidationException::withMessages(['advance_ids' => 'Uno de los anticipos ya no está disponible. Actualiza la pantalla.']);
        }
        $advance = round((float) $advances->sum('amount'), 2);
        if ($advance > $payable + 0.004) {
            throw ValidationException::withMessages(['advance_ids' => 'El anticipo es mayor que la deuda (' . FinanceDocumentPdf::money($quotation->currency, $payable) . ').']);
        }
        $payable = round($payable - $advance, 2);

        $schedule = $payable <= 0 ? [] : OrderPricing::installments($payable, (int) $data['installments'], $data['first_due_date'], (int) $data['interval_days'], $data['schedule'] ?? null)
            ?? throw ValidationException::withMessages(['schedule' => 'Las cuotas deben sumar el neto a pagar: ' . FinanceDocumentPdf::money($quotation->currency, $payable) . '.']);

        $number = DB::transaction(function () use ($r, $data, $request, $pricing, $quotation, $total, $orderDiscount, $hasDetraction, $reason, $percent, $detraction, $payable, $schedule, $advances, $advance, $details) {
            // Doble clic o dos pestañas: el segundo envío espera al primero y ya no encuentra "quoting"
            // (si no, se emitían dos órdenes con dos juegos de cuotas: la misma deuda pagable dos veces)
            $fresh = Requisition::whereKey($r->id)->lockForUpdate()->first();
            if (! $fresh || $fresh->stage !== 'quoting') {
                throw ValidationException::withMessages(['quotation_id' => 'Esta orden ya se emitió. Actualiza la pantalla.']);
            }

            // Con el anticipo bloqueado se revisa otra vez: dos órdenes a la vez no aplican el mismo anticipo
            if ($advances->isNotEmpty()) {
                $locked = PaymentInstallment::whereKey($advances->modelKeys())->whereNull('advance_applied_to_id')->lockForUpdate()->count();
                if ($locked !== $advances->count()) {
                    throw ValidationException::withMessages(['advance_ids' => 'Uno de los anticipos ya se aplicó a otra orden. Actualiza la pantalla.']);
                }
                PaymentInstallment::whereKey($advances->modelKeys())->update(['advance_applied_to_id' => $r->id]);
            }
            if ($pricing) {
                foreach ($pricing['items'] as $id => [$price, $discount, $subtotal]) {
                    $r->items()->whereKey($id)->update(['unit_price' => $price, 'discount_percent' => $discount, 'subtotal' => $subtotal]);
                }
            }
            $this->specify($r, $details);
            $column = $data['type'] === 'purchase' ? 'purchase_order_number' : 'service_order_number';
            $prefix = $data['type'] === 'purchase' ? 'OC' : 'OS';
            // OC/OS-[EMPRESA]-[SERIE]-[N]-[AÑO], misma serie (sede) que el requerimiento
            [, $number] = DocumentSequence::next($r->tenant, $prefix, DocumentSequence::seriesFrom($r->year ? $r->series : null), (int) now()->year);

            $r->quotations()->update(['is_selected' => false]);
            $quotation->update(['is_selected' => true]);

            $r->update([
                // Cubierta del todo por anticipos: no quedan cuotas y la orden queda pagada
                'stage' => $schedule ? 'ordered' : 'paid', $column => $number, 'ordered_at' => now(),
                'supplier_id' => $quotation->supplier_id, 'amount' => $total, 'discount_amount' => $orderDiscount > 0 ? $orderDiscount : null, 'amount_payable' => $payable, 'advance_amount' => $advance > 0 ? $advance : null,
                'currency' => $quotation->currency, 'exchange_rate' => $quotation->exchange_rate, 'installments' => count($schedule),
                'cash_flow_concept' => $data['cash_flow_concept'] ?? $r->cash_flow_concept,
                'has_detraction' => $hasDetraction, 'detraction_reason' => $reason, 'detraction_percent' => $percent, 'detraction_amount' => $detraction,
                'prices_include_igv' => $pricing['includes_igv'] ?? null, 'igv_rate' => $pricing['rate'] ?? null,
                'taxable_amount' => $pricing['taxable'] ?? null, 'igv_amount' => $pricing['igv'] ?? null,
            ] + collect($data)->only(['payment_terms', 'payment_method', 'payment_origin', 'priority'])->all());

            // sisgere FrmReq: al CONTADO la cuota queda programada al emitir (generar_programacion con Now);
            // a CRÉDITO las cuotas quedan por programar y Tesorería las programa
            $programmed = $data['payment_terms'] === 'CONTADO'
                ? ['scheduled_for' => now(tenant_timezone())->toDateString(), 'scheduled_by' => $request->user()->full_name] : [];
            foreach ($schedule as $i => $row) {
                $r->paymentInstallments()->create([
                    'tenant_id' => $r->tenant_id, 'installment' => $i + 1, 'due_date' => $row['due_date'], 'amount' => $row['amount'],
                    'status' => 'pending', 'payment_method' => $data['payment_method'], 'registered_by' => $request->user()->full_name,
                ] + $programmed);
            }

            return $number;
        });
        $this->audit->log('requisition.ordered', $r, ['code' => $r->code(), 'order' => $number]);
        if ($advances->isNotEmpty()) {
            $this->audit->log('requisition.advance_applied', $r, ['order' => $number, 'amount' => $advance, 'advances' => $advances->modelKeys()]);
        }

        // La OC/OS en PDF (con la firma del representante legal) al correo del proveedor, por el SMTP de la empresa
        $r->refresh()->load('supplier');
        if ($r->supplier?->email) {
            rescue(fn () => Notification::route('mail', $r->supplier->email)->notify(new SupplierDocument(
                $r->tenant, "{$number} · {$r->tenant->company_name}",
                ["Le hacemos llegar la {$number} por " . FinanceDocumentPdf::money($r->currency, $r->amount) . '.', "Detalle: {$r->detail}"],
                FinanceDocumentPdf::order($r), "{$number}.pdf",
            )), report: true);
        }

        return back()->with('success', "Orden {$number} emitida: las cuotas quedaron pendientes de pago.");
    }

    /**
     * Solicitud de cotización a varios proveedores (FrmReq › Registrar solicitud): un SC-… por
     * proveedor con las condiciones pedidas, y el PDF por correo. Reenviar a un proveedor conserva su SC.
     */
    public function sendQuoteRequests(Request $request, int $id): RedirectResponse
    {
        $r = Requisition::with('tenant')->findOrFail($id);
        abort_unless(in_array($r->stage, ['approved', 'quoting'], true), 422, 'La solicitud de cotización se envía con el requerimiento aprobado.');
        $this->requireItems($r, 'supplier_ids');
        $data = $request->validate([
            'supplier_ids'        => ['required', 'array', 'min:1', 'max:30'],
            'supplier_ids.*'      => ['integer', 'distinct', Rule::exists('suppliers', 'id')->where('tenant_id', $r->tenant_id)->where('is_active', true)->whereNull('deleted_at')],
            'delivery_mode'       => ['required', Rule::in(['pickup', 'delivery'])],
            'delivery_place'      => ['nullable', 'required_if:delivery_mode,delivery', 'string', 'max:255'],
            'quote_payment_terms' => ['nullable', 'string', 'max:100'],
            'quote_notes'         => ['nullable', 'string', 'max:300'],
        ], ['supplier_ids.required' => 'Elige al menos un proveedor.', 'supplier_ids.*.exists' => 'Uno de los proveedores no está activo.',
            'delivery_place.required_if' => 'Indica el lugar de entrega.'],
            ['delivery_mode' => 'el tipo de entrega', 'delivery_place' => 'el lugar de entrega', 'quote_payment_terms' => 'la condición de pago', 'quote_notes' => 'la observación']);

        // Lo ya firmado no se cambia: la copia en papel dejaría de coincidir con lo enviado
        if ($signed = $r->quoteRequests()->whereIn('supplier_id', $data['supplier_ids'])->whereNotNull('signed_path')->pluck('code')->implode(', ')) {
            throw ValidationException::withMessages(['supplier_ids' => "Ya tiene copia firmada y no se vuelve a emitir: {$signed}."]);
        }

        $user = $request->user();
        $requests = DB::transaction(function () use ($r, $data, $user) {
            // Con recojo en tienda se conserva el lugar de entrega que pidió el colaborador
            $r->update(collect($data)->only(['delivery_mode', 'quote_payment_terms', 'quote_notes', ...($data['delivery_mode'] === 'delivery' ? ['delivery_place'] : [])])->all());
            $snapshot = fn ($sid) => FinanceDocumentPdf::quoteSnapshot($r->load('items.product'), Supplier::findOrFail($sid), $user);

            return collect($data['supplier_ids'])->map(function ($sid) use ($r, $user, $snapshot) {
                $existing = $r->quoteRequests()->where('supplier_id', $sid)->first();
                if ($existing) {
                    $existing->update(['sent_by' => $user->full_name, 'snapshot' => $snapshot($sid)]);

                    return $existing;
                }
                [, $code] = DocumentSequence::next($r->tenant, 'SC', DocumentSequence::seriesFrom($r->year ? $r->series : null), (int) now()->year);

                return $r->quoteRequests()->create(['tenant_id' => $r->tenant_id, 'supplier_id' => $sid, 'code' => $code, 'sent_by' => $user->full_name, 'snapshot' => $snapshot($sid)]);
            });
        });
        $this->audit->log('requisition.quote_requested', $r, ['code' => $r->code(), 'requests' => $requests->pluck('code')->all()]);

        // El PDF a cada proveedor con correo (SMTP de la empresa); un fallo de correo no deshace la solicitud
        $mailed = 0;
        foreach ((new \Illuminate\Database\Eloquent\Collection($requests->all()))->load('supplier') as $q) {
            if (! $q->supplier?->email) {
                continue;
            }
            $ok = rescue(fn () => Notification::route('mail', $q->supplier->email)->notify(new SupplierDocument(
                $r->tenant, "Solicitud de cotización {$q->code} · {$r->tenant->company_name}",
                ["Le solicitamos su cotización para: {$r->detail}.", 'Adjuntamos el detalle de lo requerido y las condiciones.'],
                FinanceDocumentPdf::quoteRequest($q), "{$q->code}.pdf",
            )) ?? true, false, report: true);
            if ($ok) {
                $q->update(['emailed_at' => now()]);
                $mailed++;
            }
        }
        $without = $requests->count() - $mailed;

        return back()->with('success', "Solicitud de cotización registrada para {$requests->count()} proveedor(es)"
            . ($mailed ? ": {$mailed} enviada(s) por correo" : '') . ($without ? ". {$without} sin correo: descarga su PDF y envíalo." : '.'));
    }

    public function quoteRequestPdf(Request $request, int $id, int $quoteRequest): HttpResponse
    {
        $q = $this->visible($request)->findOrFail($id)->quoteRequests()->findOrFail($quoteRequest);

        return response(FinanceDocumentPdf::quoteRequest($q), 200, [
            'Content-Type' => 'application/pdf', 'Content-Disposition' => "inline; filename=\"{$q->code}.pdf\"", 'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Copia impresa y firmada de la solicitud (evidencia); con el requerimiento cerrado ya no se reemplaza */
    public function signedQuoteRequest(Request $request, int $id, int $quoteRequest): RedirectResponse
    {
        $r = Requisition::findOrFail($id);
        $q = $r->quoteRequests()->findOrFail($quoteRequest);
        abort_if($r->stage === 'cancelled' || ($q->signed_path && ! $r->isOpen()), 422, 'La copia firmada ya no se puede cambiar.');
        $request->validate(['file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120', new SafeUpload()]],
            ['file.required' => 'Elige la imagen o el PDF.', 'file.mimes' => 'La copia firmada debe ser PDF o imagen (JPG, PNG).', 'file.max' => 'El archivo pesa más de 5 MB.']);

        $old = $q->signed_path;
        $q->update(['signed_path' => $request->file('file')->store("finance/{$r->tenant_id}/quote-requests", self::DISK)]);
        if ($old) {
            Storage::disk(self::DISK)->delete($old);
        }
        $this->audit->log('requisition.quote_signed', $r, ['code' => $r->code(), 'request' => $q->code]);

        return back()->with('success', "Copia firmada de {$q->code} guardada.");
    }

    public function signedQuoteRequestFile(Request $request, int $id, int $quoteRequest)
    {
        return PrivateFile::response(self::DISK, $this->visible($request)->findOrFail($id)->quoteRequests()->findOrFail($quoteRequest)->signed_path);
    }

    /** Logística detalla lo que se va a cotizar, hasta que llega la primera cotización */
    public function updateItems(Request $request, int $id): RedirectResponse
    {
        $r = Requisition::findOrFail($id);
        abort_unless($this->itemsEditable($r), 422, 'Los productos se cambian con el requerimiento aprobado y sin cotizaciones registradas.');
        // Los de la app llegan sin clasificación (la usa el flujo de caja): se elige aquí
        $data = $request->validate(self::itemRules(true) + ($r->classification ? [] : ['classification' => ['required', Rule::in(Requisition::CLASSIFICATIONS)]]),
            self::ITEM_MESSAGES, self::ITEM_NAMES + ['classification' => 'la clasificación']);

        $list = fn () => $r->items()->with('product')->get()->map(fn ($i) => (float) $i->quantity . ' × ' . $i->fullName())->implode(', ');
        $before = $list();
        DB::transaction(function () use ($r, $data) {
            $r->update(array_intersect_key($data, ['classification' => 1]));
            $this->syncItems($r, $data['items']);
        });
        $this->audit->log('requisition.items_updated', $r, ['code' => $r->code(), 'from' => $before, 'to' => $list()]);

        return back()->with('success', 'Productos y servicios guardados.');
    }

    /** Columnas del Excel de ítems (sisgere FrmEXCEL: nombre, cantidad, unidad, justificación) */
    private const ITEM_COLUMNS = [
        'Producto o servicio' => ['product', ['producto', 'servicio', 'nombre', 'descripcion']],
        'Cantidad'            => ['quantity', ['cantidad', 'cant']],
        'Unidad'              => ['unit', ['unidad', 'und', 'medida']],
        // DETALLE_DOC.xlsx del ERP de escritorio trae "PLACA / REF"
        'Justificación'       => ['justification', ['justific', 'motivo', 'observ', 'placa', 'ref']],
    ];

    /** Lee un Excel de ítems y devuelve las líneas para el formulario (no guarda nada) */
    public function parseItems(Request $request): \Illuminate\Http\JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:2048']],
            ['file.required' => 'Elige el archivo Excel.', 'file.mimes' => 'El archivo debe ser Excel (.xlsx, .xls) o CSV.', 'file.max' => 'El archivo pesa más de 2 MB.']);
        $units = self::options()['units'];
        $items = [];
        $errors = [];
        foreach (\App\Modules\Core\Support\SpreadsheetRows::read($request->file('file')->getRealPath(), self::ITEM_COLUMNS) as $line => $row) {
            $product = mb_substr(trim((string) ($row['product'] ?? '')), 0, 100);
            $qty = is_numeric($row['quantity'] ?? null) ? (float) $row['quantity'] : null;
            if ($product === '' || ! $qty || $qty <= 0) {
                $errors[] = "Fila {$line}: " . ($product === '' ? 'falta el producto' : 'la cantidad debe ser un número mayor a cero') . '.';
                continue;
            }
            $unit = mb_strtoupper(trim((string) ($row['unit'] ?? '')));
            $items[] = ['product' => $product, 'quantity' => $qty, 'unit' => in_array($unit, $units, true) ? $unit : 'UNIDAD (BIENES)',
                'justification' => mb_substr(trim((string) ($row['justification'] ?? '')), 0, 250)];
            if (count($items) > 100) {
                $errors[] = 'Máximo 100 ítems por requerimiento.';
                break;
            }
        }
        if ($errors || ! $items) {
            throw ValidationException::withMessages(['file' => $items || $errors ? implode(' ', array_slice($errors, 0, 10)) : 'El archivo no tiene ítems.']);
        }

        return response()->json(['items' => $items]);
    }

    public function itemsTemplate(): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'rqi') . '.xlsx';
        \App\Modules\Core\Support\SpreadsheetRows::template($path, 'Ítems', self::ITEM_COLUMNS, ['Llanta 295/80 R22.5', 4, 'UNIDAD (BIENES)', 'Desgaste']);

        return response()->download($path, 'plantilla-items-requerimiento.xlsx')->deleteFileAfterSend();
    }

    // ------------------------------------------------------------------ privado

    /** Anticipos pagados y sin aplicar del proveedor (mostrar_anticipo de sisgere) */
    private function availableAdvances(?int $supplierId, ?string $currency): Builder
    {
        return PaymentInstallment::where('is_advance', true)->where('status', 'paid')->whereNull('advance_applied_to_id')
            ->whereHas('requisition', fn ($q) => $q->where('supplier_id', $supplierId)->when($currency, fn ($q) => $q->where('currency', $currency)));
    }

    /**
     * Precios por ítem de la orden, o null si no se ingresó ninguno (la orden toma el total de la
     * cotización, como antes). Si se ingresó alguno, todos los ítems deben tener precio.
     *
     * @return null|array{items: array<int, array{0: float, 1: float, 2: float}>, taxable: float, igv: float, total: float, rate: float, includes_igv: bool}
     */
    private function pricing(Requisition $r, array $data): ?array
    {
        $sent = collect($data['items'] ?? [])->keyBy('id');
        if ($sent->every(fn ($l) => ($l['unit_price'] ?? null) === null || $l['unit_price'] === '')) {
            return null;
        }

        $lines = [];
        foreach ($r->items as $i => $item) {
            $price = $sent[$item->id]['unit_price'] ?? null;
            if ($price === null || $price === '') {
                throw ValidationException::withMessages(['items' => 'Ingresa el precio de todos los ítems (o de ninguno, para usar el total de la cotización).']);
            }
            $lines[$item->id] = ['quantity' => (float) $item->quantity, 'unit_price' => (float) $price, 'discount_percent' => (float) ($sent[$item->id]['discount_percent'] ?? 0)];
        }

        $calc = OrderPricing::compute(array_values($lines), (bool) ($data['prices_include_igv'] ?? true));
        if ($calc['total'] <= 0) {
            throw ValidationException::withMessages(['items' => 'El total de la orden debe ser mayor a cero.']);
        }

        $items = [];
        foreach (array_keys($lines) as $n => $id) {
            $items[$id] = [$lines[$id]['unit_price'], $lines[$id]['discount_percent'], $calc['lines'][$n]];
        }

        return ['items' => $items] + $calc;
    }

    private const DISK = TreasuryWebController::VOUCHER_DISK;

    private const ITEM_MESSAGES = ['items.required' => 'Agrega al menos un producto o servicio.', 'items.min' => 'Agrega al menos un producto o servicio.'];

    private const ITEM_NAMES = ['items.*.product' => 'el producto', 'items.*.quantity' => 'la cantidad', 'items.*.detail' => 'el detalle'];

    private static function itemRules(bool $required): array
    {
        return [
            'items'                 => $required ? ['required', 'array', 'min:1', 'max:100'] : ['nullable', 'array', 'max:100'],
            'items.*.kind'          => ['nullable', Rule::in(['product', 'service'])],
            'items.*.product'       => ['required', 'string', 'max:100'],
            'items.*.detail'        => ['nullable', 'string', 'max:100'],
            'items.*.unit'          => ['nullable', 'string', 'max:50'],
            'items.*.quantity'      => ['required', 'numeric', 'min:0.001', 'max:99999999'],
            'items.*.justification' => ['nullable', 'string', 'max:100'],
        ];
    }

    private function itemsEditable(Requisition $r): bool
    {
        return in_array($r->stage, ['approved', 'quoting'], true) && ! $r->quotations()->exists();
    }

    /** No se cotiza sin decir qué (el requerimiento puede llegar solo con la glosa) */
    private function requireItems(Requisition $r, string $field): void
    {
        if ($r->items()->doesntExist()) {
            throw ValidationException::withMessages([$field => 'Primero agrega los productos o servicios que se van a cotizar.']);
        }
    }

    /** Solo los mensajes propios de este flujo; los genéricos vienen de lang/es/validation.php */
    private const MESSAGES = [
        'expires_at.after_or_equal' => 'La vigencia no puede ser anterior a la fecha de la cotización.',
    ];

    /** Sin requisitions.view_all solo se ven los propios */
    /**
     * Lo que la lista muestra sin abrir el requerimiento (informe Esolutionsnet 5.2, ADJ2/ADJ5): estado de pago,
     * armadas pagadas y monto amortizado "(N) monto", y los adjuntos (cotización, factura y vouchers 1..N).
     */
    private function paymentSummary(Requisition $r): array
    {
        $payments = $r->paymentInstallments->flatMap->cancellations->sortBy('paid_at')->values();
        $paid = round((float) $payments->sum('amount'), 2);
        $quote = $r->quotations->firstWhere('is_selected', true) ?? $r->quotations->firstWhere('file_path', '!=', null);

        return [
            'payment_status' => match (true) {
                ! in_array($r->stage, ['ordered', 'paid'], true) => null,
                $r->stage === 'paid'                             => 'cancelado',
                $paid > 0                                        => 'parcial',
                default                                          => 'pendiente',
            },
            'payments_count' => $payments->count(),
            'paid_amount'    => $paid,
            'quotation_id'   => $quote?->file_path ? $quote->id : null,
            'has_invoice'    => (bool) $r->invoice_path,
            'vouchers'       => $payments->filter(fn ($c) => $c->voucher_path)->pluck('id')->values(),
        ];
    }
    private function visible(Request $request): Builder
    {
        $user = $request->user();

        // Los pagos de RRHH (sueldos) no se listan aquí: tienen su pantalla. La jefatura inmediata ve además los Express de su equipo
        return Requisition::query()->whereNull('payroll_concept')->unless(
            $user->hasPermission('requisitions.view_all') || $user->hasPermission('requisitions.approve') || $user->hasPermission('purchasing.manage'),
            fn ($q) => $q->where(fn ($w) => $w->where('user_id', $user->id)->orWhere('requester_id', $user->id)
                ->orWhere(fn ($e) => $e->where('is_express', true)->whereIn('user_id', User::supervisedBy($user)->select('users.id')))),
        );
    }

    /**
     * Quién valida: las personas designadas en Apoderados y firmas o, si no hay, quien tenga
     * requisitions.approve. El Express (bajo el tope) lo valida la jefatura inmediata (supervisor de la
     * sede de quien solicita) o quien tenga el permiso. El Super Admin puede en cualquier empresa, también lo que él mismo
     * registró o pidió (prueba el flujo completo). Nadie más valida lo que registró o pidió.
     */
    private function canReview(Requisition $r, User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }
        if ($r->belongsToUser($user)) {
            return false;
        }
        if ($r->is_express) {
            return $user->hasPermission('requisitions.approve') || User::supervisedBy($user)->whereKey($r->user_id)->exists();
        }
        if (! $user->hasPermission('requisitions.approve')) {
            return false;
        }
        $designated = $r->designatedReviewers();

        return $user->isSuperAdmin() || $designated->isEmpty() || $designated->contains('id', $user->id);
    }

    private function editable(Request $request, int $id): Requisition
    {
        $r = $this->visible($request)->findOrFail($id);
        abort_unless($r->stage === 'requested' || $r->isUnscheduledPayment(), 422, 'Solo se edita un requerimiento que aún no se revisa ni se programa.');
        abort_unless($r->user_id === $request->user()->id || $request->user()->hasPermission('requisitions.view_all'), 403);

        return $r;
    }

    /** Agencias que se pueden elegir: las activas; al editar, la suya (su número ya lleva esa serie) */
    private function agencies(?Requisition $r): array
    {
        return filled($r?->agency) ? [$r->agency] : Branch::where('is_active', true)->where('tenant_id', current_tenant_id_or_null())->pluck('name')->all();
    }

    private function validated(Request $request, ?Requisition $r = null): array
    {
        $limit = Requisition::expressLimit(app(TenantContext::class)->getOrNull());
        $agencies = $this->agencies($r);
        $express = $request->boolean('is_express');
        // De pago (honorarios, seguros…): pide a quién, cuánto y cuándo; clasificación opcional y sin productos
        $kind = array_key_exists((string) $request->input('payment_kind'), Requisition::PAYMENT_KINDS);
        $ifPayment = fn (array $rules) => $kind ? $rules : ['exclude'];
        // Con sedes registradas la agencia es obligatoria: de ella salen el número y el lugar de entrega
        $data = $request->validate([
            'requested_at'          => ['required', 'date'],
            'detail'                => ['required', 'string', 'max:1000'],
            // Tramos con formato: inicio, largo, negrita, cursiva, subrayado y color
            'detail_format'         => ['nullable', 'array', 'max:500'],
            'detail_format.*'       => ['array:s,n,b,i,u,c'],
            'detail_format.*.s'     => ['required', 'integer', 'between:0,1000'],
            'detail_format.*.n'     => ['required', 'integer', 'between:1,1000'],
            'detail_format.*.b'     => ['boolean'],
            'detail_format.*.i'     => ['boolean'],
            'detail_format.*.u'     => ['boolean'],
            'detail_format.*.c'     => ['string', 'regex:/^#[0-9a-f]{6}$/D'],
            // Colaborador de la empresa: de su legajo salen nombre, cargo y área. Sin él (migrados), nombre y área escritos
            'requester_id'          => ['nullable', 'integer', function ($attribute, $value, $fail) use ($request, $r) {
                if (! in_array((int) $value, [$request->user()->id, $r?->requester_id], true)
                    && ! User::withoutGlobalScopes()->whereNull('deleted_at')->where('tenant_id', current_tenant_id_or_null())->where('status', 'active')->whereKey($value)->exists()) {
                    $fail('Elige un colaborador activo de la empresa.');
                }
            }],
            'area'                  => ['nullable', 'required_without:requester_id', 'string', 'max:50'],
            'requested_by'          => ['nullable', 'required_without:requester_id', 'string', 'max:50'],
            'email'                 => ['nullable', 'email', 'max:100'],
            'payment_kind'          => ['nullable', Rule::in(array_keys(Requisition::PAYMENT_KINDS))],
            'supplier_id'           => $ifPayment(['required', Rule::exists('suppliers', 'id')->where('tenant_id', current_tenant_id_or_null())->where('is_active', true)->whereNull('deleted_at')]),
            'payment_due_date'      => $ifPayment(['required', 'date']),
            'payment_method'        => $ifPayment(['required', Rule::in(Requisition::PAYMENT_METHODS)]),
            'currency'              => $ifPayment(['required', Rule::in($express ? ['PEN'] : array_keys(Requisition::CURRENCIES))]),
            'exchange_rate'         => $ifPayment(['nullable', 'required_if:currency,USD', 'numeric', 'min:0.0001', 'max:100']),
            'invoice_number'        => $ifPayment(['nullable', 'string', 'max:40']),
            'invoice_date'          => $ifPayment(['nullable', 'date', 'before_or_equal:today']),
            'classification'        => [$kind ? 'nullable' : 'required', Rule::in(Requisition::CLASSIFICATIONS)],
            'priority'              => ['required', Rule::in(Requisition::PRIORITIES)],
            'plate'                 => ['nullable', 'string', 'max:50'],
            'km'                    => ['nullable', 'string', 'max:50'],
            'agency'                => [$agencies ? 'required' : 'nullable', 'string', 'max:100', ...($agencies ? [Rule::in($agencies)] : [])],
            'site'                  => ['nullable', 'string', 'max:255'],
            'delivery_place'        => ['nullable', 'string', 'max:255'],
            // El normal puede ir solo con la glosa; el Express se ordena directo y sí los necesita
            ...($kind ? ['items' => ['exclude']] : self::itemRules($express)),
            'vehicle_id'            => ['nullable', Rule::exists('vehicles', 'id')->where('tenant_id', current_tenant_id_or_null())->whereNull('deleted_at')],
            'is_express'            => ['boolean'],
            'amount'                => $express || $kind ? ['required', 'numeric', 'min:0.01', $express ? "lt:{$limit}" : 'max:999999999'] : ['exclude'],
        ], self::MESSAGES + [
            'amount.required'    => $kind ? 'Indica el monto a pagar.' : 'Indica el monto estimado del gasto.',
            'supplier_id.exists' => 'Elige un proveedor activo.',
            'currency.in'        => $express ? 'El Express es en soles.' : 'Elige la moneda de la lista.',
            'invoice_date.before_or_equal' => 'La fecha del comprobante no puede ser futura.',
            'amount.lt'          => "El Express es para gastos menores a S/ {$limit}; usa un requerimiento normal.",
            'area.required_without'         => 'Elige el colaborador que lo pide.',
            'requested_by.required_without' => 'Elige el colaborador que lo pide.',
            'agency.required'    => 'Elige la agencia.',
            'agency.in'          => filled($r?->agency) ? 'La agencia no se cambia: el número ya lleva su serie.' : 'Elige una agencia de la lista.',
        ] + self::ITEM_MESSAGES, [
            'requested_at' => 'la fecha', 'detail' => 'la glosa', 'requested_by' => 'el colaborador', 'area' => 'el área', 'classification' => 'la clasificación',
            'priority' => 'la prioridad', 'supplier_id' => 'a quién se paga', 'payment_due_date' => 'la fecha de pago', 'payment_method' => 'el medio de pago',
            'currency' => 'la moneda', 'exchange_rate' => 'el tipo de cambio', 'amount' => 'el monto', 'invoice_number' => 'el número del comprobante', 'invoice_date' => 'la fecha del comprobante',
        ] + self::ITEM_NAMES);
        if ($person = empty($data['requester_id']) ? null : User::withoutGlobalScopes()->find($data['requester_id'])) {
            $data = RequisitionIntake::person($person) + $data;
        }

        return $data;
    }

    private function header(array $data): array
    {
        $express = (bool) ($data['is_express'] ?? false);
        // Con vehículo del maestro, la placa sale de él (la columna plate queda para los migrados)
        if (! empty($data['vehicle_id'])) {
            $data['plate'] = Vehicle::find($data['vehicle_id'])?->plate;
        }

        if (! empty($data['payment_kind'])) {
            return ['detail_format' => $data['detail_format'] ?? null, 'is_express' => $express, 'exchange_rate' => $data['currency'] === 'USD' ? $data['exchange_rate'] : null]
                + collect($data)->except(['items'])->all();
        }

        // El monto estimado solo se guarda en el Express (en soles); el normal lo fija la cotización
        return ['detail_format' => $data['detail_format'] ?? null, 'is_express' => $express, 'amount' => $express ? $data['amount'] : null, 'payment_kind' => null] + ($express ? ['currency' => 'PEN'] : [])
            + collect($data)->except(['items', 'is_express', 'amount'])->all();
    }

    /** Reemplaza las líneas; el producto se busca por nombre en la empresa o se crea */
    /**
     * Completa el detalle de cada línea al emitir la orden (HAL-12), sin tocar su cantidad ni su precio cotizado:
     * el producto pasa a ser el de esa medida, con su propio stock, y la línea conserva su nombre genérico.
     */
    private function specify(Requisition $r, array $details): void
    {
        $changes = [];
        foreach ($r->items()->with('product')->orderBy('id')->get()->values() as $n => $item) {
            [$generic, $current] = $item->parts();
            $detail = trim((string) ($details[$item->id] ?? $current));
            if ($detail === trim((string) $current)) {
                continue;
            }
            $product = $this->catalogProduct($r, $item->kind, $generic, $detail, $item->product?->unit, "items.{$n}.detail");
            $changes[] = $item->fullName() . ' → ' . trim("{$generic} {$detail}");
            $item->update(['product_id' => $product->id, 'detail' => $detail ?: null]);
        }
        if ($changes) {
            $this->audit->log('requisition.items_specified', $r, ['code' => $r->code(), 'changes' => implode(', ', $changes)]);
        }
    }

    /** Producto del catálogo para ese nombre y detalle; si no existe, se crea */
    private function catalogProduct(Requisition $r, string $kind, string $product, ?string $detail, ?string $unit, string $field): Product
    {
        $name = RequisitionItem::catalogName($kind, $product, $detail);
        if (mb_strlen($name) > 100) {
            throw ValidationException::withMessages([$field => 'El producto con su detalle pasa de 100 caracteres.']);
        }

        return Product::firstOrCreate(['tenant_id' => $r->tenant_id, 'name' => $name], ['unit' => $unit, 'classification' => $r->classification]);
    }

    private function syncItems(Requisition $r, array $items): void
    {
        $r->items()->delete();
        foreach (array_values($items) as $n => $item) {
            // Sin tipo (Excel): lo dice su unidad de medida
            $kind = $item['kind'] ?? (($item['unit'] ?? null) === 'UNIDAD (SERVICIOS)' ? 'service' : 'product');
            $product = $this->catalogProduct($r, $kind, $item['product'], $item['detail'] ?? null, $item['unit'] ?? null, "items.{$n}.detail");
            $r->items()->create([
                'product_id' => $product->id, 'kind' => $kind, 'detail' => filled($item['detail'] ?? null) ? trim($item['detail']) : null, 'quantity' => $item['quantity'], 'justification' => $item['justification'] ?? null,
            ]);
        }
    }

    private function form(Requisition $r): Response
    {
        return Inertia::render('Finance/Pages/Requisitions/Form', [
            'requisition' => [
                ...$r->only(['id', 'detail', 'detail_format', 'area', 'position', 'requested_by', 'requester_id', 'email', 'classification', 'priority', 'plate', 'km', 'agency', 'site', 'delivery_place', 'is_express', 'amount', 'vehicle_id',
                    'payment_kind', 'supplier_id', 'payment_method', 'currency', 'exchange_rate', 'invoice_number']),
                'payment_due_date' => $r->payment_due_date?->toDateString(), 'invoice_date' => $r->invoice_date?->toDateString(),
                'code'         => $r->exists ? $r->code() : null,
                'requested_at' => ($r->requested_at ?? now())->format('Y-m-d'),
                'items'        => $r->exists
                    ? $r->items->map(fn ($i) => ['kind' => $i->kind, 'product' => $i->parts()[0], 'detail' => $i->parts()[1] ?? '', 'unit' => $i->product?->unit, 'quantity' => (float) $i->quantity, 'justification' => $i->justification ?? ''])
                    : [],
            ],
            'products' => Product::orderBy('name')->limit(1000)->get(['name', 'unit']),
            'options'  => self::options(),
            // A quién se paga en un requerimiento de pago (los activos; se registran en Proveedores)
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->limit(1000)->get(['id', 'name', 'ruc']),
            'vehicles' => Vehicle::where('is_active', true)->orderBy('plate')->get(['id', 'plate', 'brand', 'model', 'type']),
            // Agencias (sisgere: MOSTRAR_AGENCIA); al elegir una se llenan sede y lugar de entrega con su dirección
            // y se ve el N.º que tocará con su serie (sisgere: seriereq + mostrar_nroreq)
            'branches' => Branch::where('is_active', true)->orderBy('name')->get(['name', 'address', 'code', 'document_series'])
                ->map(fn (Branch $b) => ['name' => $b->name, 'address' => $b->address, 'place' => RequisitionIntake::place($b), 'next_code' => $this->nextCode($b)]),
            'next_code' => $this->nextCode(request()->user()->primaryBranch()->first() ?? request()->user()->assignedBranch),
            // Colaborador (sisgere MOSTRAR_colaborador): personal activo de la empresa con sus agencias; al elegir uno se
            // llenan correo y cargo. Quien registra siempre está (gerencia de otra empresa del grupo con acceso a esta)
            'collaborators' => User::where('tenant_id', current_tenant_id_or_null())->where('status', 'active')
                ->with(['branches:id,name', 'assignedBranch:id,name'])->orderBy('first_name')->orderBy('last_name')->limit(2000)->get()
                ->when(request()->user()->tenant_id, fn ($all) => $all->contains('id', request()->user()->id) ? $all : $all->push(request()->user()))
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name, 'email' => $u->email, 'position' => $u->position,
                    'agencies' => $u->branches->pluck('name')->push($u->assignedBranch?->name)->filter()->unique()->values()])->values(),
        ]);
    }

    private function nextCode(?Branch $branch): ?string
    {
        $tenant = app(TenantContext::class)->getOrNull();

        return $tenant ? DocumentSequence::peek($tenant, 'RQ', DocumentSequence::seriesFor($branch, $tenant), (int) now()->year) : null;
    }

    public static function options(): array
    {
        return [
            'classifications' => Requisition::CLASSIFICATIONS,
            'payment_kinds'   => Requisition::PAYMENT_KINDS,
            'currencies'      => Requisition::CURRENCIES,
            'payment_terms'   => Requisition::PAYMENT_TERMS,
            'payment_methods' => Requisition::PAYMENT_METHODS,
            'priorities'      => Requisition::PRIORITIES,
            'express_limit'   => Requisition::expressLimit(app(TenantContext::class)->getOrNull()),
            'payment_origins' => Requisition::PAYMENT_ORIGINS,
            'cash_flow_concepts' => config('finance.cash_flow_concepts'),
            'detraction_reasons' => collect(config('finance.detraction_reasons'))->map(fn ($r, $code) => ['code' => (string) $code, 'label' => "{$code} - {$r[0]}", 'percent' => $r[1]])->values(),
            'units'           => ['UNIDAD (BIENES)', 'UNIDAD (SERVICIOS)', 'CAJA', 'PAQUETE', 'JUEGO', 'KIT', 'PAR', 'DOCENA', 'KILOGRAMO', 'GRAMO',
                'LITRO', 'GALON', 'METRO', 'METRO CUADRADO', 'METRO CUBICO', 'TONELADAS', 'BOLSA', 'BALDE', 'CILINDRO', 'RESMA', 'PIEZAS', 'TUBOS'],
        ];
    }
}
