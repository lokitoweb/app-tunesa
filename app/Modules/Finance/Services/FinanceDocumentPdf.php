<?php

namespace App\Modules\Finance\Services;

use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\Core\Models\User;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\QuoteRequest;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Models\Supplier;
use Dompdf\Dompdf;
use Dompdf\Options;

/**
 * PDF oficiales de la traza: OC/OS (firma de quien aprobó el requerimiento) y OP (firma de
 * la persona designada que autorizó el pago). Una sola plantilla para todos.
 */
final class FinanceDocumentPdf
{
    public static function order(Requisition $r): string
    {
        $r->loadMissing(['items.product', 'supplier', 'tenant']);
        $isPurchase = (bool) $r->purchase_order_number;

        return self::render([
            'title'     => $isPurchase ? 'ORDEN DE COMPRA' : ($r->service_order_number ? 'ORDEN DE SERVICIO' : ($r->payment_kind ? mb_strtoupper(\App\Modules\Finance\Models\Requisition::PAYMENT_KINDS[$r->payment_kind]) : 'PAGO DIRECTO')),
            'number'    => $r->orderNumber(),
            'date'      => $r->ordered_at?->timezone(tenant_timezone())->format('d/m/Y'),
            'tenant'    => $r->tenant,
            'supplier'  => $r->supplier,
            'rows'      => [
                ['Requerimiento', $r->is_direct_payment ? null : $r->code()], ['Documento', $r->is_direct_payment || $r->payment_kind ? $r->invoice_number : null], ['Detalle', $r->detail], $r->position ? ['Cargo', $r->position] : ['Área', $r->area], ['Placa', $r->plate],
                ['Condición', trim("{$r->payment_terms} · {$r->payment_method}", ' ·')], ['Cuotas', $r->installments],
                ['Descuento', (float) $r->discount_amount > 0 ? '− ' . self::money($r->currency, $r->discount_amount) : null],
                ['Detracción', $r->detraction_reason ? "{$r->detraction_reason} - " . config("finance.detraction_reasons.{$r->detraction_reason}.0")
                    . " · {$r->detraction_percent} %: " . self::money($r->currency, $r->detraction_amount) : null],
                ['Neto a pagar', $r->detraction_reason ? self::money($r->currency, $r->amount_payable) : null],
            ],
            // [producto, unidad, cantidad, precio unitario, descuento %, importe]; sin precios, solo las 3 primeras
            'items'     => $r->items->map(fn ($i) => [$i->fullName(), $i->product?->unit, (float) $i->quantity,
                $i->unit_price !== null ? (float) $i->unit_price : null, (float) $i->discount_percent, $i->subtotal !== null ? (float) $i->subtotal : null])->all(),
            'amount'    => (float) $r->amount,
            'currency'  => $r->currency,
            // Valor venta, IGV y total (como VORDEN_COMPRA de sisgere); null si la orden no lleva precios por ítem
            'breakdown' => $r->igv_rate !== null ? [
                'taxable' => (float) $r->taxable_amount, 'igv' => (float) $r->igv_amount, 'rate' => (float) $r->igv_rate,
                'includes_igv' => (bool) $r->prices_include_igv,
            ] : null,
            'signature' => $r->reviewed_by_id ? self::legalSignature($r->tenant_id, $r->legal_signer_id) : null,
        ]);
    }

    /** Lo que se le pide a un proveedor, tal como se envía: cambios posteriores no alteran su solicitud */
    public static function quoteSnapshot(Requisition $r, Supplier $supplier, ?User $author): array
    {
        $legal = Signatory::legalFor($r->tenant_id);

        return [
            'requisition'   => $r->code(),
            'delivery_mode' => $r->delivery_mode,
            'delivery_place' => $r->delivery_mode === 'delivery' ? $r->delivery_place : null,
            'payment_terms' => $r->quote_payment_terms,
            'notes'         => $r->quote_notes,
            'supplier'      => $supplier->only(['name', 'ruc', 'address', 'phone', 'email']),
            'items'         => $r->items->map(fn ($i) => ['kind' => $i->kind, 'name' => $i->parts()[0], 'detail' => $i->parts()[1],
                'unit' => $i->product?->unit, 'quantity' => (float) $i->quantity, 'reference' => $i->justification])->all(),
            'prepared_by'   => ['id' => $author?->id, 'name' => $author?->full_name],
            'authorized_by' => ['id' => $legal?->user_id, 'name' => $legal?->user?->full_name],
        ];
    }

    /**
     * Solicitud de cotización con el formato de sisgere (CRsolcoti): elaborado por (solo el nombre de quien la
     * hizo), autorizado por (representante legal, con su firma) y recibido por (a mano).
     */
    public static function quoteRequest(QuoteRequest $q): string
    {
        $q->loadMissing(['requisition.items.product', 'requisition.tenant', 'supplier']);
        // Las emitidas antes de guardar la copia se arman con los datos actuales
        $s = $q->snapshot ?? ['prepared_by' => ['id' => null, 'name' => $q->sent_by]] + self::quoteSnapshot($q->requisition, $q->supplier, null);
        $legalId = $s['authorized_by']['id'];

        return self::pdf(view('finance.quote-request', [
            's' => $s, 'number' => $q->code, 'date' => $q->created_at?->timezone(tenant_timezone())->format('d/m/Y'),
            'tenant' => $q->requisition->tenant, 'logo' => self::logo($q->requisition->tenant),
            'signs' => ['Elaborado por' => [$s['prepared_by']['name'], null],
                'Autorizado por' => [$s['authorized_by']['name'], $legalId ? self::legalSignature($q->tenant_id, $legalId)['image'] : null]],
        ])->render());
    }

    /** Logo de la empresa (nunca el de la plataforma) como data URI */
    private static function logo(?Tenant $tenant): ?string
    {
        $path = $tenant?->logo_path;
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        if (! $path || ! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg', 'webp'], true) || ! $disk->exists($path)) {
            return null;
        }

        return 'data:' . $disk->mimeType($path) . ';base64,' . base64_encode($disk->get($path));
    }

    public static function paymentOrder(PaymentInstallment $p): string
    {
        $p->loadMissing(['requisition.supplier.bankAccounts', 'requisition.selectedQuotation', 'requisition.tenant', 'requisition.employee.profile']);
        $r = $p->requisition;
        // Pago de RRHH: el beneficiario es el colaborador y su cuenta del legajo (enmascarada en el PDF)
        $account = $r->isPayroll() ? $r->payrollAccount() : null;
        $payee = $r->isPayroll() ? (object) ['name' => $r->employee?->full_name, 'ruc' => 'DNI ' . $r->employee?->document_number] : $r->supplier;
        $accounts = $r->isPayroll()
            ? trim(($account['bank'] ?? '') . ($account['number'] ? ' ' . \App\Modules\HR\Models\EmployeeProfile::mask($account['number']) : ''))
            : $r->supplierAccounts()->implode(' · ');

        return self::render([
            'title'     => 'ORDEN DE PAGO',
            'number'    => sprintf('OP-%s-%02d', $r->orderNumber(), $p->installment),
            'date'      => $p->scheduled_for?->format('d/m/Y'),
            'tenant'    => $r->tenant,
            'supplier'  => $payee,
            'rows'      => [
                ['Orden', $r->orderNumber()], ['Concepto', $r->isPayroll() ? $r->detail : null],
                ['Requerimiento', $r->isPayroll() ? null : $r->code()], ['Factura', trim("{$r->invoice_number} " . ($r->invoice_date?->format('d/m/Y') ?? ''))],
                ['Cuota', "{$p->installment} de {$r->installments}"], ['Vence', $p->due_date?->format('d/m/Y')],
                [$r->isPayroll() ? 'Cuenta del colaborador' : 'Cuentas del proveedor', $accounts],
            ],
            'items'     => [],
            'amount'    => round((float) $p->amount - (float) $p->paid_amount, 2),
            'currency'  => $r->currency,
            'signature' => $p->authorized_by_id ? self::legalSignature($p->tenant_id, $p->legal_signer_id) : null,
        ]);
    }

    /** "S/ 1,200.00" — mismo formato en PDF y correos */
    public static function money(?string $currency, float|string|null $amount): string
    {
        return ($currency === 'USD' ? 'US$' : ($currency === 'EUR' ? '€' : 'S/')) . ' ' . number_format((float) $amount, 2, '.', ',');
    }

    /**
     * Firma del representante legal: el que quedó en el documento o, si no tiene, el vigente de la empresa.
     * Sin firma cargada (o sin representante designado) queda el espacio para firmar a mano.
     */
    private static function legalSignature(int $tenantId, ?int $userId): array
    {
        $signatory = $userId
            ? Signatory::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('user_id', $userId)->first()
            : Signatory::legalFor($tenantId);
        // Aunque la persona ya no esté en la empresa, el documento conserva su nombre
        $user = User::withoutGlobalScopes()->find($signatory?->user_id ?? $userId);

        return ['label' => 'Representante legal', 'name' => $user?->full_name, 'position' => $signatory?->position, 'image' => $signatory?->signatureDataUri()];
    }

    private static function render(array $data): string
    {
        $settings = TenantSetting::forTenant($data['tenant']);

        return self::pdf(view('finance.document', $data + ['company' => $settings->tradeName(), 'color' => $settings->primaryColor(), 'logo' => self::logo($data['tenant'])])->render());
    }

    private static function pdf(string $html): string
    {
        $options = new Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }
}
