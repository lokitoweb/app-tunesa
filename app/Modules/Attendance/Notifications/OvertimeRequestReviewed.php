<?php

namespace App\Modules\Attendance\Notifications;

use App\Modules\Attendance\Models\OvertimeRequest;
use App\Modules\Core\Notifications\AppNotification;

/** Al colaborador: su jefatura aprobó o rechazó su solicitud de horas extra */
class OvertimeRequestReviewed extends AppNotification
{
    public function __construct(public readonly OvertimeRequest $request) {}

    public function type(): string
    {
        return 'overtime.request_' . $this->request->status; // overtime.request_approved | overtime.request_rejected
    }

    public function title(): string
    {
        return $this->approved() ? 'Solicitud de horas extra aprobada' : 'Solicitud de horas extra rechazada';
    }

    public function body(): string
    {
        $what = 'del ' . $this->request->work_date?->format('d/m/Y') . ' (' . $this->request->rangeLabel() . ')';

        return $this->approved()
            ? "Te aprobaron las horas extra {$what}. Se pagan las que marques, hasta lo aprobado."
            : "No aprobaron tus horas extra {$what}." . ($this->request->review_notes ? ' Motivo: ' . $this->request->review_notes : '');
    }

    public function payload(): array
    {
        return [
            'overtime_request_id' => $this->request->id,
            'work_date'           => $this->request->work_date?->toDateString(),
            'status'              => $this->request->status,
            'screen'              => 'overtime',
        ];
    }

    private function approved(): bool
    {
        return $this->request->status === OvertimeRequest::APPROVED;
    }
}
