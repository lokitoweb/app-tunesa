<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use App\Modules\Attendance\Models\Attendance;
use App\Modules\Attendance\Services\AttendanceCalendarService;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeeShift;
use App\Modules\HR\Models\Holiday;
use App\Modules\HR\Models\Shift;
use App\Modules\Core\Models\Position;
use App\Modules\Core\Models\TenantSetting;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\Payroll\Models\Payslip;
use App\Modules\Core\Models\User;
use App\Modules\Core\Models\EmployeeBranch;
use App\Modules\Training\Services\TrainingEnrollmentService;
use App\Modules\Integrations\Services\IntegrationDispatcher;
use App\Modules\Core\Services\NotificationDispatcher;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Permisos por empresa y rol, una vez por request o job (User::permissionSlugs); se limpia solo entre jobs
        $this->app->scoped(\App\Modules\Core\Models\User::PERMISSION_MEMO, fn () => new \ArrayObject);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Sesión de la app que se renueva con el uso (antes vencía a los 30 días del ingreso aunque se usara a diario,
        // y cerraba la sesión a media jornada): cada día de uso la lleva a auth.mobile_token_days desde hoy.
        // Solo vence si no se abre en ese plazo; contraseña nueva, baja o "cerrar sesiones" la siguen cortando.
        \App\Modules\Core\Support\MobileSession::register();

        // Cada request parte sin permisos memorizados (en tests y servidores que reutilizan el proceso)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Routing\Events\RouteMatched::class, fn () => \App\Modules\Core\Models\User::forgetPermissionMemo());

        // Al terminar `php artisan migrate` (cada despliegue) los roles y permisos
        // del sistema quedan al día con RolesAndPermissionsSeeder: un permiso o rol
        // nuevo en el código ya no exige correr el seeder a mano.
        // También sin migraciones nuevas (NoPendingMigrations): un cambio de
        // permisos en el código no siempre trae una migración.
        \Illuminate\Support\Facades\Event::listen(
            [\Illuminate\Database\Events\MigrationsEnded::class, \Illuminate\Database\Events\NoPendingMigrations::class],
            function ($event) {
                if (($event->method ?? 'up') === 'up' && ! $this->app->runningUnitTests()) {
                    \App\Modules\Core\Support\SystemRoles::sync();
                }
            },
        );

        // El panel web usa Bootstrap 5
        Paginator::useBootstrapFive();

        // Proxies de confianza (ver config/app.php): vale también con config:cache
        TrustProxies::at(config('app.trusted_proxies'));

        // Límite usado por el grupo 'api' en bootstrap/app.php (ThrottleRequests:api)
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Notificaciones in-app (canal database) desde los eventos de los modelos:
        // cubren API, panel web y cargas masivas por igual.
        $notify = fn () => app(NotificationDispatcher::class);
        LeaveRequest::created(fn (LeaveRequest $m) => $notify()->leaveCreated($m));
        LeaveRequest::updated(fn (LeaveRequest $m) => $notify()->leaveUpdated($m));
        Payslip::created(fn (Payslip $m) => $notify()->payslipSaved($m, created: true));
        Payslip::updated(fn (Payslip $m) => $notify()->payslipSaved($m));
        EmployeeDocument::updated(fn (EmployeeDocument $m) => $notify()->documentUpdated($m));
        Attendance::updated(fn (Attendance $m) => $notify()->attendanceUpdated($m));
        EmployeeShift::created(fn (EmployeeShift $m) => $notify()->shiftAssigned($m, created: true));
        EmployeeShift::updated(fn (EmployeeShift $m) => $notify()->shiftAssigned($m));
        TenantSetting::saved(fn (TenantSetting $m) => $notify()->appSettingsSaved($m));

        // Capacitaciones: al dar de alta a alguien o cambiarle sucursal, área o
        // cargo recibe los cursos publicados que le corresponden
        $trainings = fn () => app(TrainingEnrollmentService::class);
        $syncTrainings = function (User $user) use ($trainings) {
            try {
                $trainings()->syncUser($user);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('No se pudieron asignar capacitaciones: ' . $e->getMessage(), ['user_id' => $user->id]);
            }
        };
        User::created(fn (User $u) => $syncTrainings($u));
        User::updated(fn (User $u) => $u->wasChanged(['department_id', 'position', 'status', 'role']) ? $syncTrainings($u) : null);
        EmployeeBranch::saved(fn (EmployeeBranch $p) => ($u = User::withoutGlobalScopes()->find($p->user_id)) ? $syncTrainings($u) : null);

        // Integraciones de "Marca y app": webhook (marcaciones y permisos) y
        // endpoint de notificaciones (cada aviso in-app). Encolados y firmados.
        $integrations = fn () => app(IntegrationDispatcher::class);
        Attendance::created(fn (Attendance $m) => $integrations()->attendanceSaved($m, created: true));
        Attendance::updated(fn (Attendance $m) => $integrations()->attendanceSaved($m));
        LeaveRequest::updated(fn (LeaveRequest $m) => $integrations()->leaveUpdated($m));
        Event::listen(function (NotificationSent $event) use ($integrations) {
            if ($event->channel === 'database' && $event->response instanceof DatabaseNotification) {
                $integrations()->notificationCreated($event->notifiable, $event->response);
            }
        });

        // Calendario con semáforo: un cambio en una jornada o un permiso invalida la caché de ese mes
        $bumpAttendance = function (Attendance $m) {
            foreach (array_filter([$m->work_date?->toDateString(), $m->getOriginal('work_date') ? \Carbon\Carbon::parse($m->getOriginal('work_date'))->toDateString() : null]) as $day) {
                AttendanceCalendarService::bump($m->tenant_id, $day);
            }
        };
        Attendance::saved($bumpAttendance);
        Attendance::deleted($bumpAttendance);
        $bumpLeave = function (LeaveRequest $m) {
            if (! $m->start_date || ! $m->end_date) {
                return;
            }
            for ($d = $m->start_date->copy()->startOfMonth(); $d->lte($m->end_date); $d->addMonthNoOverflow()) {
                AttendanceCalendarService::bump($m->tenant_id, $d->toDateString());
            }
        };
        LeaveRequest::saved($bumpLeave);
        LeaveRequest::deleted($bumpLeave);

        // Lo que se ve en todos los meses (plantilla del horario, asignaciones, feriados y datos del colaborador
        // que muestra el calendario): renueva al instante los meses cerrados que estaban en caché
        $bumpAll = fn ($m) => AttendanceCalendarService::bumpAll($m->tenant_id);
        foreach ([Shift::class, EmployeeShift::class, Holiday::class] as $model) {
            $model::saved($bumpAll);
            $model::deleted($bumpAll);
        }
        // Solo los datos del colaborador que muestra el calendario (no el último acceso u otros campos). Altas y bajas
        // no hacen falta: la clave de cada página lleva a sus personas
        User::updated(function (User $u) use ($bumpAll) {
            if ($u->wasChanged(['first_name', 'last_name', 'employee_code', 'position', 'avatar_path', 'hire_date', 'termination_date'])) {
                $bumpAll($u);
            }
        });
        // Renombrar un cargo actualiza users.position con una consulta (sin eventos de User)
        Position::updated(function (Position $p) use ($bumpAll) {
            if ($p->wasChanged('name')) {
                $bumpAll($p);
            }
        });

        // Los permisos sembrados (RolesAndPermissionsSeeder) funcionan como
        // abilities de Gate: $user->can('shifts.manage'), @can en Blade, etc.
        Gate::before(function (User $user, string $ability) {
            return $user->hasPermission($ability) ? true : null;
        });
    }
}
