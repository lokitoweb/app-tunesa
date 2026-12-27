<?php

namespace App\Modules\Finance\Notifications;

use App\Modules\Core\Notifications\AppNotification;
use App\Modules\Finance\Models\PettyCashBatch;
use App\Modules\Finance\Services\FinanceDocumentPdf;

/** Importación de caja chica: a los responsables del área cuando espera su autorización, y a quien importó cuando la revisan */
class PettyCashBatchNotice extends AppNotification
{
    public function __construct(public readonly PettyCashBatch $batch) {}

    public function type(): string
    {
        return 'petty_cash.import_' . $this->batch->status;
    }

    public function title(): string
    {
        return ['pending' => 'Caja chica por autorizar', 'authorized' => 'Caja chica autorizada', 'rejected' => 'Caja chica rechazada'][$this->batch->status];
    }

    public function body(): string
    {
        $b = $this->batch;

        return implode(' · ', array_filter([
            $b->department?->name, $b->branch?->name, $b->cash_box,
            $b->expenses()->count() . ' gastos por ' . FinanceDocumentPdf::money('PEN', (float) $b->expenses()->sum('amount')),
            $b->reason ? "Motivo: {$b->reason}" : null,
        ]));
    }

    public function payload(): array
    {
        return ['petty_cash_batch_id' => $this->batch->id];
    }
}
