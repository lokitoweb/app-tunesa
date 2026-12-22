<?php

namespace App\Modules\Attendance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Position;
use App\Modules\Core\Models\User;
use App\Modules\Attendance\Services\AttendanceEvidence;
use App\Modules\Core\Support\PrivateFile;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * AttendanceWebController (Web)
 *
 * Gestión, auditoría visual y aprobación de asistencias,
 * geocercas registradas, fotos selfie y justificaciones.
 */
class AttendanceWebController extends Controller
{
    /**
     * Listado general de asistencias con filtros forenses.
     */
    public function index(Request $request): View|\Illuminate\Http\RedirectResponse
    {
        $tenantId = current_tenant_id_or_null();

        // Rango de fechas por defecto: hoy
        $startDate = $request->input('start_date', Carbon::today()->toDateString());
        $endDate   = $request->input('end_date', Carbon::today()->toDateString());

        $query = Attendance::forTenant($tenantId)
            ->whereBetween('work_date', [$startDate, $endDate])
            ->with(['user', 'branch', 'shift'])
            ->orderBy('work_date', 'desc')
            ->orderBy('clock_in_at', 'desc');

        // Filtro por sucursal
        if ($branchId = $request->input('branch_id')) {
            $query->where('branch_id', $branchId);
        }

        // Filtro por estado
        if ($request->input('status') === 'suspicious') {
            $query->where('is_suspicious', true);
        } elseif ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        // Filtro por cargo: del catálogo (position_id) o, en fichas antiguas, el cargo escrito con ese nombre
        $positions = $tenantId ? Position::where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect();
        if ($request->input('position_id') === 'none') {
            $query->whereHas('user', fn ($u) => $u->whereNull('position_id')->where(fn ($w) => $w->whereNull('position')->orWhere('position', '')));
        } elseif ($position = $positions->firstWhere('id', (int) $request->input('position_id'))) {
            $query->whereHas('user', fn ($u) => $u->where('position_id', $position->id)
                ->orWhere(fn ($w) => $w->whereNull('position_id')->where('position', $position->name)));
        }

        // Filtro por cumplimiento de geocerca
        if ($request->filled('within_geofence')) {
            $query->where('clock_in_within_geofence', $request->boolean('within_geofence'));
        }

        // Filtro por búsqueda de empleado
        if ($search = $request->input('search')) {
            $query->whereHas('user', function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhere('employee_code', 'like', "%{$search}%");
            });
        }

        $perPage = in_array((int) $request->input('per_page'), [10, 20, 50, 100], true) ? (int) $request->input('per_page') : 20;
        $attendances = $query->paginate($perPage)->withQueryString();
        $branches = Branch::forTenant($tenantId)->get();

        // Conteo rápido para cabecera de filtros
        $summary = [
            'total'      => Attendance::forTenant($tenantId)->whereBetween('work_date', [$startDate, $endDate])->count(),
            'on_time'    => Attendance::forTenant($tenantId)->whereBetween('work_date', [$startDate, $endDate])->where('status', 'present')->count(),
            'late'       => Attendance::forTenant($tenantId)->whereBetween('work_date', [$startDate, $endDate])->where('status', 'late')->count(),
            'out_of_geo' => Attendance::forTenant($tenantId)->whereBetween('work_date', [$startDate, $endDate])->where('clock_in_within_geofence', false)->count(),
        ];

        return view('attendance.index', compact(
            'attendances',
            'branches',
            'startDate',
            'endDate',
            'summary',
            'positions'
        ));
    }

    /**
     * Vista de detalle y auditoría individual de la marcación.
     */
    public function show(int $id, AttendanceEvidence $evidence): View
    {
        $tenantId = current_tenant_id_or_null();

        $attendance = Attendance::forTenant($tenantId)
            ->with(['user', 'branch', 'shift', 'reviewer', 'punches' => fn ($q) => $q->orderBy('server_time')->orderBy('id')])
            ->findOrFail($id);

        $evidence->recordView($attendance);
        $integrity = $evidence->integrity($attendance->punches);

        return view('attendance.show', compact('attendance', 'integrity'));
    }

    /**
     * Evidencia en JSON para el modal del listado: selfies (URL temporal),
     * hora exacta, sucursal y punto GPS contra el radio de la geocerca.
     */
    public function evidence(int $id, AttendanceEvidence $evidence): JsonResponse
    {
        $attendance = Attendance::with(['user', 'branch', 'shift'])->findOrFail($id);

        return response()->json($evidence->detail($attendance));
    }

    /**
     * Aprueba o rechaza la justificación enviada por el empleado.
     */
    public function reviewJustification(Request $request, int $id): RedirectResponse
    {
        $tenantId = current_tenant_id_or_null();
        $attendance = Attendance::forTenant($tenantId)->findOrFail($id);

        $validated = $request->validate([
            'justification_status' => ['required', 'in:approved,rejected'],
            'review_notes'         => ['nullable', 'string', 'max:500'],
            'justification_paid'   => ['nullable', 'in:0,1'],
            'justified_time'       => ['nullable', 'regex:/^\d{1,2}:[0-5]\d$/'],
        ], ['justified_time.regex' => 'Escribe el tiempo a reconocer en horas y minutos, por ejemplo 2:55.']);
        [$hours, $minutes] = array_map('intval', explode(':', $validated['justified_time'] ?? '0:0'));

        $attendance->reviewJustification(Auth::user(), $validated['justification_status'], $validated['review_notes'] ?? null,
            isset($validated['justification_paid']) ? (bool) $validated['justification_paid'] : null,
            isset($validated['justified_time']) ? $hours * 60 + $minutes : null);

        $action = $validated['justification_status'] === 'approved' ? 'aprobada' : 'rechazada';

        return back()->with('success', "La justificación fue {$action} correctamente.");
    }

    /**
     * Archivo de sustento de la justificación (disco privado).
     */
    public function justificationFile(int $id)
    {
        $attendance = Attendance::findOrFail($id);

        return PrivateFile::response('private', $attendance->justification_file);
    }
}
