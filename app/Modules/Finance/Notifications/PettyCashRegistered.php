<?php

namespace App\Modules\Finance\Notifications;

use App\Modules\Core\Notifications\AppNotification;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Services\FinanceDocumentPdf;

/** A quien administra la caja chica y a los supervisores de la agencia: se registró un ingreso o un egreso */
class PettyCashRegistered extends AppNotification
{
    public function __construct(public readonly PettyCashExpense $expense) {}

    public function type(): string
    {
        return 'petty_cash.registered';
    }

    public function title(): string
    {
        return $this->expense->movement === 'INGRESO' ? 'Ingreso en caja chica' : 'Egreso de caja chica';
    }

    public function body(): string
    {
        $e = $this->expense;

        return implode(' · ', array_filter([
            $e->branch?->name,
            $e->date?->format('d/m/Y'),
            $e->category,
            $e->beneficiary,
            FinanceDocumentPdf::money($e->currency ?: 'PEN', (float) $e->amount),
            $e->authorizer ? 'autoriza ' . $e->authorizer->full_name : null,
        ]));
    }

    public function payload(): array
    {
        return ['petty_cash_id' => $this->expense->id, 'receipt' => $this->expense->receipt_number];
    }
}
