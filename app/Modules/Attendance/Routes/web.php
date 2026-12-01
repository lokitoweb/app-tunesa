<?php

use App\Modules\Attendance\Controllers\Web\AbsenceWebController;
use App\Modules\Attendance\Controllers\Web\AttendanceEditWebController;
use App\Modules\Attendance\Controllers\Web\AttendanceWebController;
use App\Modules\Attendance\Controllers\Web\CalendarWebController;
use App\Modules\Attendance\Controllers\Web\HoursReportWebController;
use App\Modules\Attendance\Controllers\Web\LiveBoardController;
use App\Modules\Attendance\Controllers\Web\OffShiftAuthorizationWebController;
use App\Modules\Attendance\Controllers\Web\TripLogWebController;
use App\Modules\Attendance\Controllers\Web\PunchAttemptWebController;
use App\Modules\Attendance\Controllers\Web\ReportWebController;
use Illuminate\Support\Facades\Route;

// Attendance (panel web): marcaciones, faltas, reportes y tablero en vivo
Route::middleware(['auth', 'web.tenant'])->group(function () {
    // Control de Asistencias, faltas y auditoría GPS / Selfie
    Route::prefix('attendance')->name('attendance.')->middleware('can:attendance.view_all')->group(function () {
        Route::get('/', [AttendanceWebController::class, 'index'])->name('index');
        Route::get('/attempts', [PunchAttemptWebController::class, 'index'])->name('attempts');
        Route::get('/{id}', [AttendanceWebController::class, 'show'])->name('show')->whereNumber('id');
        Route::get('/{id}/evidence', [AttendanceWebController::class, 'evidence'])->name('evidence')->whereNumber('id');
        Route::post('/{id}/review', [AttendanceWebController::class, 'reviewJustification'])->name('review')->middleware('can:attendance.review')->whereNumber('id');
        Route::get('/{id}/justification-file', [AttendanceWebController::class, 'justificationFile'])->name('justification-file')->whereNumber('id');
    });

    // Reportes analíticos y exportación
    Route::prefix('reports')->name('reports.')->middleware('can:reports.view')->group(function () {
        Route::get('/', [ReportWebController::class, 'index'])->name('index');
        Route::get('/export/excel', [ReportWebController::class, 'exportExcel'])->name('export.excel')->middleware('can:reports.export');
        Route::get('/export/pdf', [ReportWebController::class, 'exportPdf'])->name('export.pdf')->middleware('can:reports.export');

        // Reporte de horas y faltas (vista previa + Excel / PDF)
        Route::get('/hours', [HoursReportWebController::class, 'index'])->name('hours');
        Route::get('/hours/excel', [HoursReportWebController::class, 'excel'])->name('hours.excel')->middleware('can:reports.export');
        Route::get('/hours/pdf', [HoursReportWebController::class, 'pdf'])->name('hours.pdf')->middleware('can:reports.export');
        // Tareo por colaborador (botón de Marcaciones y GPS)
        Route::get('/tareo/excel', [HoursReportWebController::class, 'tareo'])->name('tareo.excel')->middleware('can:reports.export');

        // Reporte mensual automático (enlace firmado de la notificación)
        Route::get('/monthly/{tenant}/{period}', [HoursReportWebController::class, 'monthly'])->name('monthly.download')
            ->whereNumber('tenant')->where('period', '\\d{4}-\\d{2}')
            ->middleware(['signed', 'can:reports.export']);
    });

    // Tablero en vivo (supervisores: solo su equipo)
    Route::get('/live', [LiveBoardController::class, 'index'])->name('live.index');

    // Control de faltas: programación contra marcaciones (mismo cálculo que el calendario)
    Route::get('/absences', [AbsenceWebController::class, 'index'])->name('attendance.absences');

    // Calendario con semáforo (RRHH: toda la empresa; supervisor: su equipo)
    Route::get('/attendance-calendar', [CalendarWebController::class, 'index'])->name('attendance.calendar');
    Route::get('/attendance-calendar/excel', [CalendarWebController::class, 'excel'])->name('attendance.calendar.excel')->middleware('can:reports.export');
    Route::get('/attendance-calendar/day', [CalendarWebController::class, 'day'])->name('attendance.calendar.day');
    Route::get('/attendance-calendar/person/{id}', [CalendarWebController::class, 'person'])->name('attendance.calendar.person');

    // Corrección manual de una jornada (RRHH: toda la empresa; supervisor: su equipo; lo propio con
    // attendance.edit_own). Sin middleware de permiso: ManualAttendanceEdit::canEdit decide (403) en ambas.
    Route::group([], function () {
        Route::get('/attendance-calendar/person/{id}/day/{date}', [AttendanceEditWebController::class, 'edit'])->name('attendance.manual.edit')
            ->whereNumber('id')->where('date', '\\d{4}-\\d{2}-\\d{2}');
        Route::put('/attendance-calendar/person/{id}/day/{date}', [AttendanceEditWebController::class, 'update'])->name('attendance.manual.update')
            ->whereNumber('id')->where('date', '\\d{4}-\\d{2}-\\d{2}');
    });
    Route::get('/live/data', [LiveBoardController::class, 'data'])->name('live.data');

    // Marcación fuera de turno (RRHH, Gerencia y administración)
    Route::middleware('can:attendance.authorize_offshift')->prefix('attendance-offshift')->name('attendance.offshift.')->group(function () {
        Route::get('/', [OffShiftAuthorizationWebController::class, 'index'])->name('index');
        Route::post('/', [OffShiftAuthorizationWebController::class, 'store'])->name('store')->middleware('throttle:30,1');
        Route::delete('/{id}', [OffShiftAuthorizationWebController::class, 'destroy'])->name('destroy')->whereNumber('id');
    });

    // Bitácora de viajes de choferes (cargos con «Control por viajes»): ida y vuelta firmada por el supervisor
    Route::middleware('can:attendance.trips')->prefix('attendance-trips')->name('attendance.trips.')->group(function () {
        Route::get('/', [TripLogWebController::class, 'index'])->name('index');
        Route::get('/export', [TripLogWebController::class, 'export'])->name('export');
        Route::post('/sheets', [TripLogWebController::class, 'storeSheet'])->name('sheets.store')->middleware('throttle:20,1');
        Route::get('/sheets/{id}', [TripLogWebController::class, 'downloadSheet'])->name('sheets.download')->whereNumber('id');
        Route::delete('/sheets/{id}', [TripLogWebController::class, 'destroySheet'])->name('sheets.destroy')->whereNumber('id');
        Route::post('/', [TripLogWebController::class, 'store'])->name('store')->middleware('throttle:60,1');
        Route::put('/{id}', [TripLogWebController::class, 'update'])->name('update')->whereNumber('id')->middleware('throttle:60,1');
        Route::delete('/{id}', [TripLogWebController::class, 'destroy'])->name('destroy')->whereNumber('id');
    });

    // Marcar mi asistencia desde el panel: jefaturas y oficina (attendance.web_punch) o con un plan de contingencia vigente
    Route::get('/my-punch', [\App\Modules\Attendance\Controllers\Web\MyPunchWebController::class, 'show'])->name('attendance.my-punch');
    Route::post('/my-punch', [\App\Modules\Attendance\Controllers\Web\MyPunchWebController::class, 'store'])->name('attendance.my-punch.store')->middleware('throttle:10,1');

    // Plan de contingencia: se marca desde Mi espacio mientras la app no funciona (RR. HH.)
    Route::middleware('can:attendance.contingency')->prefix('attendance-contingency')->name('attendance.contingency.')->group(function () {
        Route::get('/', [\App\Modules\Attendance\Controllers\Web\ContingencyWebController::class, 'index'])->name('index');
        Route::post('/', [\App\Modules\Attendance\Controllers\Web\ContingencyWebController::class, 'store'])->name('store')->middleware('throttle:20,1');
        Route::post('/{id}/end', [\App\Modules\Attendance\Controllers\Web\ContingencyWebController::class, 'end'])->name('end')->whereNumber('id');
    });
});
