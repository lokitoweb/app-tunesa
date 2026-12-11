<?php

namespace App\Modules\Attendance\Controllers\Api;

use App\Modules\Attendance\Models\OvertimeRequest;
use App\Modules\Attendance\Services\OvertimeRequests;
use App\Modules\Core\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Solicitudes de horas extra (reglas en OvertimeRequests).
 *
 * Colaborador: /api/attendance/overtime-requests
 * Jefatura:    /api/approvals/overtime-requests (su equipo; RR. HH. toda la empresa)
 */
class OvertimeRequestController extends Controller
{
    public function __construct(private readonly OvertimeRequests $requests) {}

    /** Mis solicitudes de un mes (por defecto el actual) */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['sometimes', 'integer', 'between:1,12'],
            'year'  => ['sometimes', 'integer', 'between:2020,2100'],
        ]);
        $month = (int) ($validated['month'] ?? now(tenant_timezone())->month);
        $year = (int) ($validated['year'] ?? now(tenant_timezone())->year);

        $items = OvertimeRequest::where('user_id', $request->user()->id)
            ->whereYear('work_date', $year)->whereMonth('work_date', $month)
            ->with('reviewer:id,first_name,last_name')
            ->orderByDesc('work_date')->orderByDesc('start_time')
            ->get();

        return response()->json(['success' => true, 'data' => $items->map(fn ($r) => $this->format($r))]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'work_date'  => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time'   => ['required', 'date_format:H:i'],
            'reason'     => ['required', 'string', 'max:1000'],
        ], [
            'reason.required' => 'El motivo es obligatorio.',
        ]);

        $overtime = $this->requests->create($request->user(), $validated);

        return response()->json(['success' => true, 'message' => 'Solicitud enviada.', 'data' => $this->format($overtime)], 201);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $overtime = OvertimeRequest::where('user_id', $request->user()->id)->findOrFail($id);
        $this->requests->cancel($overtime);

        return response()->json(['success' => true, 'message' => 'Solicitud cancelada.', 'data' => $this->format($overtime)]);
    }

    /** Por revisar de mi equipo (sin las mías) */
    public function pendingApprovals(Request $request): JsonResponse
    {
        $user = $request->user();
        $items = $this->requests->approvable($user)
            ->where('status', OvertimeRequest::PENDING)->where('user_id', '!=', $user->id)
            ->with('employee:id,first_name,last_name,employee_code')
            ->orderBy('work_date')->orderBy('start_time')
            ->limit(100)->get();

        return response()->json(['success' => true, 'data' => $items->map(fn ($r) => $this->format($r, withEmployee: true))]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        return $this->review($request, $id, OvertimeRequest::APPROVED);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        return $this->review($request, $id, OvertimeRequest::REJECTED);
    }

    private function review(Request $request, int $id, string $decision): JsonResponse
    {
        $request->validate(['notes' => [$decision === OvertimeRequest::REJECTED ? 'required' : 'sometimes', 'nullable', 'string', 'max:1000']],
            ['notes.required' => 'Indica el motivo del rechazo.']);

        $overtime = $this->requests->approvable($request->user())->findOrFail($id);
        $this->requests->review($overtime, $request->user(), $decision, $request->input('notes'));

        return response()->json([
            'success' => true,
            'message' => $decision === OvertimeRequest::APPROVED ? 'Horas extra aprobadas.' : 'Horas extra rechazadas.',
            'data'    => $this->format($overtime->fresh(['employee', 'reviewer']), withEmployee: true),
        ]);
    }

    private function format(OvertimeRequest $r, bool $withEmployee = false): array
    {
        return [
            'id'           => $r->id,
            'work_date'    => $r->work_date?->toDateString(),
            'start_time'   => substr((string) $r->start_time, 0, 5),
            'end_time'     => substr((string) $r->end_time, 0, 5),
            'hours'        => (float) $r->hours,
            'reason'       => $r->reason,
            'status'       => $r->status,
            'review_notes' => $r->review_notes,
            'reviewer'     => $r->reviewer?->full_name,
            'reviewed_at'  => $r->reviewed_at?->toIso8601String(),
            'created_at'   => $r->created_at?->toIso8601String(),
        ] + ($withEmployee ? ['employee' => $r->employee ? [
            'id' => $r->employee->id, 'name' => $r->employee->full_name, 'employee_code' => $r->employee->employee_code,
        ] : null] : []);
    }
}
