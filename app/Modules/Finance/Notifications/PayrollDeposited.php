<?php

namespace App\Modules\Finance\Notifications;

use App\Modules\Core\Notifications\AppNotification;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Services\FinanceDocumentPdf;

/** Al colaborador, en la campana y la app: Tesorería depositó su pago de RRHH (el correo con el voucher sale aparte) */
class PayrollDeposited extends AppNotification
{
    public function __construct(public readonly PaymentInstallment $installment, public readonly float $amount, public readonly ?string $operation = null) {}

    public function type(): string
    {
        return 'payroll.deposited';
    }

    public function title(): string
    {
        return 'Se depositó tu pago';
    }

    public function body(): string
    {
        $r = $this->installment->requisition;
        $account = $r->payrollAccount();

        return sprintf('%s %s: %s%s%s.',
            Requisition::PAYROLL_CONCEPTS[$r->payroll_concept] ?? 'Pago',
            $r->payroll_period,
            FinanceDocumentPdf::money($r->currency, $this->amount),
            $account['bank'] ? " en {$account['bank']}" : '',
            $this->operation ? ", operación {$this->operation}" : '');
    }

    public function payload(): array
    {
        return ['requisition_id' => $this->installment->requisition_id, 'period' => $this->installment->requisition->payroll_period, 'operation' => $this->operation];
    }
}
