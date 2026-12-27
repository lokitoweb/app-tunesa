<?php

namespace App\Modules\Finance\Notifications;

use App\Modules\Core\Notifications\AppNotification;
use App\Modules\Finance\Models\AssetTransfer;

/** Traslado de un activo: al destino cuando va en camino, y a quien lo envió cuando lo reciben */
class AssetTransferNotice extends AppNotification
{
    public function __construct(public readonly AssetTransfer $transfer) {}

    public function type(): string
    {
        return 'asset_transfer.' . $this->transfer->status;
    }

    public function title(): string
    {
        return ['pending' => 'Activo en camino a tu sede', 'received' => 'Activo recibido', 'cancelled' => 'Traslado de activo anulado'][$this->transfer->status];
    }

    public function body(): string
    {
        $t = $this->transfer;

        return implode(' · ', array_filter(["{$t->asset?->code} {$t->asset?->name}", 'De ' . ($t->from?->name ?? 'sin sede') . " a {$t->to?->name}",
            $t->status === 'pending' ? 'La recepción se confirma en la sede de destino' : null, $t->closing_notes]));
    }

    public function payload(): array
    {
        return ['asset_transfer_id' => $this->transfer->id];
    }
}
