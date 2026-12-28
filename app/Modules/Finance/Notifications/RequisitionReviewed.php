<?php

namespace App\Modules\Finance\Notifications;

use App\Modules\Core\Notifications\AppNotification;
use App\Modules\Core\Support\TenantMailer;
use App\Modules\Finance\Models\Requisition;
use Illuminate\Notifications\Messages\MailMessage;

/** A quien solicitó: su requerimiento fue INGRESADO, ACEPTADO o RECHAZADO (correo por el SMTP de la empresa) */
class RequisitionReviewed extends AppNotification
{
    public function __construct(public readonly Requisition $requisition) {}

    protected function channels(object $notifiable): array
    {
        return $notifiable->email ? ['database', 'mail'] : ['database'];
    }

    public function type(): string
    {
        // requisition.requested | .approved | .rejected; el de pago pasa directo a 'ordered' al aprobarse
        return 'requisition.' . ($this->requisition->stage === 'ordered' ? 'approved' : $this->requisition->stage);
    }

    public function title(): string
    {
        if ($this->requisition->stage === 'ordered' && ! $this->requisition->reviewed_by_id) {
            return 'Pago enviado a Tesorería'; // honorarios, seguros…: sin aprobación
        }

        return match ($this->requisition->stage) {
            'requested' => 'Requerimiento ingresado',
            'approved', 'ordered' => 'Requerimiento aceptado',
            default     => 'Requerimiento rechazado',
        };
    }

    public function body(): string
    {
        $body = "{$this->requisition->code()}: {$this->requisition->detail}";

        return $this->requisition->stage === 'rejected' && $this->requisition->notes ? "{$body}. Motivo: {$this->requisition->notes}" : $body;
    }

    public function payload(): array
    {
        return ['requisition_id' => $this->requisition->id, 'screen' => 'requisitions'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject("{$this->title()} · {$this->requisition->code()}")
            ->greeting("Hola, {$notifiable->first_name}")
            ->line($this->body());
        // Un colaborador sin acceso a Requerimientos recibe el aviso sin un enlace que no podría abrir
        if ($notifiable->hasPermission('requisitions.create')) {
            $mail->action('Ver requerimiento', route('requisitions.show', $this->requisition->id));
        }

        return TenantMailer::apply($mail, $notifiable);
    }
}
