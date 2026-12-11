<?php

namespace App\Modules\Attendance\Notifications;

use App\Modules\Attendance\Models\OvertimeRequest;
use App\Modules\Core\Notifications\AppNotification;

/** A la jefatura y RR. HH.: un colaborador pidió horas extra */
class OvertimeRequestSubmitted extends AppNotification
{
    public function __construct(public readonly OvertimeRequest $request) {}

    public function type(): string
    {
        return 'overtime.request_submitted';
    }

    public function title(): string
    {
        return 'Horas extra por aprobar';
    }

    public function body(): string
    {
        return sprintf('%s pidió horas extra el %s, de %s (%s h).',
            $this->request->employee?->full_name ?? 'Un colaborador',
            $this->request->work_date?->format('d/m/Y'),
            str_replace(' – ', ' a ', $this->request->rangeLabel()),
            rtrim(rtrim(number_format((float) $this->request->hours, 2, '.', ''), '0'), '.'));
    }

    public function payload(): array
    {
        return [
            'overtime_request_id' => $this->request->id,
            'employee_id'         => $this->request->user_id,
            'screen'              => 'approvals',
        ];
    }
}
