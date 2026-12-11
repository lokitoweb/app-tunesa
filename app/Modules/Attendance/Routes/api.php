<?php

use App\Modules\Attendance\Controllers\Api\Admin\AttendanceDetailController;
use App\Modules\Attendance\Controllers\Api\AttendanceController;
use App\Modules\Attendance\Controllers\Api\AttendanceSyncController;
use App\Modules\Attendance\Controllers\Api\OvertimeRequestController;
use App\Modules\Attendance\Controllers\Api\PunchAttemptController;
use Illuminate\Support\Facades\Route;

// Attendance (API): marcación, sincronización offline, tableros y reportes.
// Convenciones de middleware en Core/Routes/api.php.
Route::middleware('api.tenant')->group(function () {
    // Sincronización en lote de marcaciones hechas sin conexión
    Route::middleware(['permission:attendance.mark', 'throttle:30,1', 'onboarding.approved'])->group(function () {
        Route::post('v1/attendances/sync-batch', [AttendanceSyncController::class, 'syncBatch']);
        Route::post('attendances/sync-batch',    [AttendanceSyncController::class, 'syncBatch']);
    });

    Route::prefix('attendance')->group(function () {
        Route::middleware('permission:attendance.view_own')->group(function () {
            Route::get('today',   [AttendanceController::class, 'today']);
            Route::get('history', [AttendanceController::class, 'history']);
            Route::post('{id}/justification', [AttendanceController::class, 'submitJustification'])->whereNumber('id');
            // Solicitud de horas extra (día, horario y motivo); la revisa su jefatura
            Route::get('overtime-requests', [OvertimeRequestController::class, 'index']);
            Route::post('overtime-requests/{id}/cancel', [OvertimeRequestController::class, 'cancel'])->whereNumber('id');
        });
        Route::post('overtime-requests', [OvertimeRequestController::class, 'store'])
            ->middleware(['permission:attendance.mark', 'throttle:20,1']);
        Route::middleware(['permission:attendance.mark', 'onboarding.approved'])->group(function () {
            Route::post('clock-in',    [AttendanceController::class, 'clockIn']);
            Route::post('break-start', [AttendanceController::class, 'breakStart']);
            Route::post('break-end',   [AttendanceController::class, 'breakEnd']);
            Route::post('clock-out',   [AttendanceController::class, 'clockOut']);
            // Confirmar una marca enviada sin respuesta (señal lenta), sin reenviar la foto
            Route::get('punches/{clientUuid}', [AttendanceController::class, 'confirmPunch'])
                ->where('clientUuid', '[0-9a-fA-F-]{36}')->middleware('throttle:30,1');
        });
        // Bloqueos que hizo la app antes de enviar (GPS falso, impreciso, fuera del radio)
        Route::post('attempts', [PunchAttemptController::class, 'store'])
            ->middleware(['permission:attendance.mark', 'throttle:30,1']);
    });

    Route::prefix('admin')->group(function () {
        Route::middleware('permission:attendance.view_all')->group(function () {
            Route::get('dashboard/live',  [AttendanceController::class, 'liveDashboard']);
            Route::get('dashboard/stats', [AttendanceController::class, 'dashboardStats']);
            Route::get('attendance/{id}', [AttendanceDetailController::class, 'show'])->whereNumber('id');
        });
        Route::get('reports/attendance', [AttendanceController::class, 'report'])
            ->middleware('permission:reports.view');
        Route::get('reports/attendance/export', [AttendanceController::class, 'exportReport'])
            ->middleware('permission:reports.export');
        Route::middleware('permission:attendance.review')->group(function () {
            Route::post('attendance/{id}/approve-justification', [AttendanceController::class, 'approveJustification']);
            Route::post('attendance/{id}/reject-justification',  [AttendanceController::class, 'rejectJustification']);
        });
    });

    Route::middleware('permission:leave.approve_team,leave.approve_all')->prefix('approvals/overtime-requests')->group(function () {
        Route::get('/',             [OvertimeRequestController::class, 'pendingApprovals']);
        Route::post('{id}/approve', [OvertimeRequestController::class, 'approve'])->whereNumber('id');
        Route::post('{id}/reject',  [OvertimeRequestController::class, 'reject'])->whereNumber('id');
    });

    Route::middleware('permission:attendance.view_team')->prefix('supervisor')->group(function () {
        Route::get('attendance/live', [AttendanceController::class, 'teamLive']);
        Route::get('attendance',      [AttendanceController::class, 'teamReport']);
    });
});
