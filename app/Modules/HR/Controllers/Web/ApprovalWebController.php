<?php

namespace App\Modules\HR\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Models\OvertimeRequest;
use App\Modules\Attendance\Services\OvertimeApproval;
use App\Modules\Attendance\Services\OvertimeRequests;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\HR\Services\LeaveApprovers;
use App\Modules\Core\Models\User;
use App\Modules\Core\Support\PrivateFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * ApprovalWebController (Web)
 *
 * Bandeja de aprobaciones con flujo por estados (pendiente → aprobado /
 * rechazado) para vacaciones, permisos, licencias médicas y justificaciones
 * de asistencia, y horas extra. El supervisor solo ve a su equipo; RRHH y el
 * administrador ven toda la empresa.
 */
class ApprovalWebController extends Controller
{
    public function __construct(private readonly OvertimeApproval $overtime, private readonly OvertimeRequests $overtimeRequests) {}

    public function index(Request $request): View
    {
        $user   = Auth::user();
        $tab    = $request->input('tab', 'leave');
        $status = $request->input('status', 'pending');

        abort_unless(in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true), 404);
        if ($tab === 'justifications' && ! $user->can('attendance.review')) {
            $tab = 'leave';
        }
        if ($tab === 'overtime' && $status === 'cancelled') {
            $status = 'pending';
        }

        $counts = [
            'leave'          => $this->leaveQuery($user)->where('status', 'pending')->count(),
            'justifications' => $user->can('attendance.review')
                ? Attendance::where('justification_status', 'pending')->count()
                : 0,
            'overtime'       => $this->overtime->pendingCount($user),
            'overtime_requests' => $this->overtimeRequests->pendingCount($user),
        ];

        $perPage = in_array((int) $request->input('per_page'), [10, 20, 50, 100], true) ? (int) $request->input('per_page') : 20;

        $search = trim((string) $request->string('search')->limit(100, ''));
        $dayRequests = collect();
        if ($tab === 'overtime_requests') {
            $items = $this->overtimeRequests->approvable($user)
                ->where('status', $status)
                ->tap(fn ($q) => $this->whosePerson($q, 'employee', $search))
                ->with(['employee:id,first_name,last_name,employee_code,avatar_path', 'reviewer:id,first_name,last_name'])
                ->orderBy($status === 'pending' ? 'work_date' : 'reviewed_at', $status === 'pending' ? 'asc' : 'desc')
                ->orderBy('start_time')
                ->paginate($perPage)
                ->withQueryString();
        } elseif ($tab === 'overtime') {
            $items = $this->overtime->query($user)
                ->where('overtime_status', $status)
                ->tap(fn ($q) => $this->whosePerson($q, 'user', $search))
                ->with(['user:id,first_name,last_name,employee_code,avatar_path', 'branch:id,name', 'shift:id,name,daily_hours', 'overtimeReviewer:id,first_name,last_name'])
                ->orderBy($status === 'pending' ? 'work_date' : 'overtime_reviewed_at', $status === 'pending' ? 'asc' : 'desc')
                ->orderBy('id')
                ->paginate($perPage)
                ->withQueryString();
        } elseif ($tab === 'justifications') {
            $items = Attendance::where('justification_status', $status === 'cancelled' ? 'none' : $status)
                ->tap(fn ($q) => $this->whosePerson($q, 'user', $search))
                ->with([
                    'user:id,first_name,last_name,employee_code,avatar_path',
                    'branch:id,name',
                    'shift:id,name,start_time,end_time,grace_period_minutes',
                    'reviewer:id,first_name,last_name',
                ])
                ->orderByDesc('work_date')
                ->paginate($perPage)
                ->withQueryString();
        } else {
            $items = $this->leaveQuery($user)
                ->where('status', $status)
                ->tap(fn ($q) => $this->whosePerson($q, 'employee', $search))
                ->when($request->type, fn ($q) => $q->where('type', $request->type))
                ->with([
                    'employee:id,first_name,last_name,employee_code,avatar_path,department_id', 'reviewer:id,first_name,last_name',
                    // "Revisa": jefe de área o supervisor de sede, y RR. HH.
                    'employee.department.head:' . LeaveApprovers::COLUMNS, 'employee.branches.supervisors:' . LeaveApprovers::COLUMNS,
                ])
                ->orderBy('start_date')
                ->paginate($perPage)
                ->withQueryString();
        }

        if ($tab === 'overtime' && $items->isNotEmpty()) {
            // Motivo que dio el colaborador al pedir esas horas extra (si las pidió)
            $dayRequests = OvertimeRequest::whereIn('user_id', $items->pluck('user_id')->unique())
                ->whereIn('work_date', $items->map(fn ($a) => $a->work_date->toDateString())->unique())
                ->where('status', '!=', OvertimeRequest::CANCELLED)->orderBy('start_time')->get()
                ->groupBy(fn ($r) => $r->user_id . '|' . $r->work_date->toDateString());
        }

        return view('approvals.index', compact('items', 'tab', 'status', 'counts', 'dayRequests', 'search'));
    }

    /** Aprobar o rechazar una solicitud de vacaciones / permiso / licencia */
    public function reviewLeave(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'notes'    => ['required_if:decision,rejected', 'nullable', 'string', 'max:1000'],
            'with_pay' => ['nullable', 'in:0,1'],
        ], [
            'notes.required_if' => 'Indica el motivo del rechazo.',
        ]);

        $user  = Auth::user();
        $leave = $this->leaveQuery($user)->findOrFail($id);

        if ($leave->user_id === $user->id) {
            return back()->with('error', 'No puedes aprobar tus propias solicitudes.');
        }

        if (! $leave->isPending()) {
            return back()->with('error', 'La solicitud ya fue revisada.');
        }

        $leave->review($user, $validated['decision'], $validated['notes'] ?? null,
            isset($validated['with_pay']) ? (bool) $validated['with_pay'] : null);

        return back()->with('success', 'Solicitud ' . ($validated['decision'] === 'approved' ? 'aprobada' : 'rechazada') . '.');
    }

    /** Aprobar (todas o menos horas) o rechazar las horas extra de una jornada */
    public function reviewOvertime(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'hours'    => ['nullable', 'numeric', 'min:0', 'max:24'],
            'notes'    => ['nullable', 'string', 'max:500'],
        ]);

        $attendance = $this->overtime->query(Auth::user())->findOrFail($id);
        $this->overtime->review($attendance, Auth::user(), $validated['decision'],
            isset($validated['hours']) ? (float) $validated['hours'] : null, $validated['notes'] ?? null);

        return back()->with('success', 'Horas extra ' . ($validated['decision'] === 'approved' ? 'aprobadas' : 'rechazadas') . '.');
    }

    /**
     * Aprobar (con todas sus horas calculadas) o rechazar varias jornadas a la vez. Rechazar exige el motivo,
     * que queda en cada jornada y en la bitácora, igual que el rechazo de una por una (OvertimeApproval::review).
     */
    public function approveOvertimeBulk(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids'      => ['required', 'array', 'max:100'],
            'ids.*'    => ['integer'],
            'decision' => ['nullable', 'in:approved,rejected'],
            'notes'    => ['required_if:decision,rejected', 'nullable', 'string', 'max:500'],
        ], [
            'ids.required'      => 'Marca al menos una jornada.',
            'notes.required_if' => 'Indica el motivo del rechazo.',
        ]);

        $user = Auth::user();
        $decision = $validated['decision'] ?? Attendance::OVERTIME_APPROVED;
        $done = 0;

        $this->overtime->query($user)
            ->whereIn('id', $validated['ids'])
            ->where('overtime_status', Attendance::OVERTIME_PENDING)
            ->where('user_id', '!=', $user->id)
            ->get()
            ->each(function (Attendance $attendance) use ($user, $decision, $validated, &$done) {
                $this->overtime->review($attendance, $user, $decision, null, $validated['notes'] ?? null);
                $done++;
            });

        $verb = $decision === Attendance::OVERTIME_APPROVED ? ['aprobó', 'aprobaron'] : ['rechazó', 'rechazaron'];

        return back()->with('success', $done === 1 ? "Se {$verb[0]} 1 jornada con horas extra." : "Se {$verb[1]} {$done} jornadas con horas extra.");
    }

    /** Aprobar o rechazar una solicitud de horas extra (la decisión se aplica a la jornada de ese día) */
    public function reviewOvertimeRequest(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,rejected'],
            'notes'    => ['required_if:decision,rejected', 'nullable', 'string', 'max:500'],
        ], ['notes.required_if' => 'Indica el motivo del rechazo.']);

        $overtime = $this->overtimeRequests->approvable(Auth::user())->findOrFail($id);
        $this->overtimeRequests->review($overtime, Auth::user(), $validated['decision'], $validated['notes'] ?? null);

        return back()->with('success', 'Solicitud de horas extra ' . ($validated['decision'] === 'approved' ? 'aprobada' : 'rechazada') . '.');
    }

    /** Sustento adjunto de una solicitud (certificado médico, etc.) */
    public function leaveAttachment(int $id)
    {
        $leave = $this->leaveQuery(Auth::user())->findOrFail($id);

        return PrivateFile::response('private', $leave->attachment_path, "sustento-solicitud-{$leave->id}." . pathinfo((string) $leave->attachment_path, PATHINFO_EXTENSION));
    }

    /** Buscador por colaborador: cada palabra debe estar en su nombre, apellidos, código o documento («Acosta José» en cualquier orden) */
    private function whosePerson(Builder $query, string $relation, string $search): void
    {
        $words = preg_split('/[\s,%_]+/u', $search, -1, PREG_SPLIT_NO_EMPTY);
        if (! $words) {
            return;
        }

        $query->whereHas($relation, function ($person) use ($words) {
            foreach ($words as $word) {
                $person->where(fn ($w) => $w->where('first_name', 'like', "%{$word}%")
                    ->orWhere('last_name', 'like', "%{$word}%")
                    ->orWhere('employee_code', 'like', "%{$word}%")
                    ->orWhere('document_number', 'like', "%{$word}%"));
            }
        });
    }

    private function leaveQuery(User $user): Builder
    {
        return LeaveRequest::approvableBy($user);
    }
}
