<?php

namespace App\Modules\Finance\Notifications;

use App\Modules\Core\Notifications\AppNotification;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Services\FinanceDocumentPdf;

/**
 * Tesorería registró un pago (total o una armada) de una orden o pago directo: a quien lo pidió, quien lo aprobó
 * y el área responsable (PaymentNotices). Lleva N.º de orden, proveedor, monto, armada y N.º de operación.
 */
class RequisitionPaid extends AppNotification
{
    public function __construct(public readonly PaymentInstallment $installment, public readonly float $amount, public readonly ?string $operation = null) {}

    public function type(): string
    {
        return 'requisition.paid';
    }

    public function title(): string
    {
        return 'Se registró un pago';
    }

    public function body(): string
    {
        $r = $this->installment->requisition;
        $parts = array_filter([
            $r->orderNumber(),
            $r->supplier?->name,
            ($r->is_direct_payment ? '' : "armada {$this->installment->installment}: ") . FinanceDocumentPdf::money($r->currency, $this->amount),
            $this->operation ? "op. {$this->operation}" : null,
            ($r->is_direct_payment || $r->payment_kind) && ! $r->invoice_path ? 'sin factura: regularízala' : null,
        ]);

        return implode(' · ', $parts) . " · {$r->detail}";
    }

    public function payload(): array
    {
        return ['requisition_id' => $this->installment->requisition_id, 'installment' => $this->installment->installment,
            'operation' => $this->operation, 'screen' => 'requisitions'];
    }
}
