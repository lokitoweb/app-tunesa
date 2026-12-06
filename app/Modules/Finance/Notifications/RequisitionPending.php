<?php

namespace App\Modules\Finance\Notifications;

/** A quien valida: hay un requerimiento por aprobar o rechazar */
class RequisitionPending extends RequisitionReviewed
{
    public function type(): string
    {
        return 'requisition.pending';
    }

    public function title(): string
    {
        return 'Requerimiento por aprobar';
    }

    public function body(): string
    {
        return "{$this->requisition->requested_by} · " . parent::body();
    }
}
