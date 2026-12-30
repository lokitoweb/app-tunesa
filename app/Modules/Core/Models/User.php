<?php

namespace App\Modules\Core\Models;

use App\Modules\Attendance\Models\Attendance;
use App\Modules\HR\Models\EmployeeDocument;
use App\Modules\HR\Models\EmployeeProfile;
use App\Modules\HR\Models\EmployeeShift;
use App\Modules\HR\Models\LeaveRequest;
use App\Modules\Payroll\Models\Payslip;
use App\Modules\HR\Models\UniformDelivery;
use App\Modules\HR\Models\UniformSize;
use App\Modules\Core\Models\Concerns\BelongsToBranchScope;
use App\Modules\Core\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/**
 * Modelo User
 * Cubre todos los roles del sistema desde super_admin hasta employee.
 *
 * @property int    $id
 * @property int    $tenant_id
 * @property string $role
 * @property string $status
 * @property string $email
 */
class User extends Authenticatable
{
    use BelongsToTenant, HasApiTokens, HasFactory, Notifiable, SoftDeletes, BelongsToBranchScope;

    /** Alcance por sede: [columna de sede, columna de colaborador] (BelongsToBranchScope) */
    public const BRANCH_SCOPE = [null, 'id'];

    protected $fillable = [
        'tenant_id',
        'first_name',
        'last_name',
        'email',
        'password',
        'document_number',
        'document_type',
        'phone',
        'avatar_path',
        'birth_date',
        'gender',
        'role',
        'custom_role_id',
        'status',
        'employee_code',
        'hire_date',
        'termination_date',
        'contract_type',
        'base_salary',
        'bonus',
        'position',
        'department',
        'fcm_token',
        'fcm_token_updated_at',
        'notification_preferences',
        'must_change_password',
        'temp_password_expires_at',
        'department_id',
        'position_id',
        'scope_type',
        'scope_zone_id',
        'scope_branch_id',
        'roaming_attendance_enabled',
    ];

    /** Alcance territorial (users.scope_type). Ver App\Modules\Core\Services\OrgScope */
    public const SCOPE_GLOBAL = 'global';
    public const SCOPE_ZONE   = 'zone';
    public const SCOPE_BRANCH = 'branch';
    public const SCOPES = [
        self::SCOPE_GLOBAL => 'Toda la empresa',
        self::SCOPE_ZONE   => 'Una zona',
        self::SCOPE_BRANCH => 'Una sede',
    ];

    /**
     * Jerarquía de rangos: nadie puede crear, editar ni asignar un rol de
     * rango superior al propio (ver canAssignRole / canManage).
     */
    public const ROLE_RANKS = [
        'super_admin'   => 100,
        'company_admin' => 80,
        'hr_manager'    => 60,
        'manager'       => 60, // Gerencia: mismo nivel que RRHH (uno no crea al otro)
        'accountant'    => 50,
        'logistics'     => 50,
        'treasury'      => 50,
        'supervisor'    => 40,
        'employee'      => 20,
    ];

    /** Caché en memoria (no persistida) para consultas derivadas del rol */
    protected array $permissionCache = [];

    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'birth_date'        => 'date',
        'hire_date'         => 'date',
        'termination_date'  => 'date',
        'base_salary'       => 'decimal:2',
        'bonus'             => 'decimal:2',
        'password'          => 'hashed',
        'locked_until'         => 'datetime',
        'last_login_at'        => 'datetime',
        'fcm_token_updated_at' => 'datetime',
        'must_change_password' => 'boolean',
        'temp_password_expires_at' => 'datetime',
        'roaming_attendance_enabled' => 'boolean',
        'failed_login_attempts' => 'integer',
        'notification_preferences' => 'array',
    ];

    /**
     * Al desactivar o suspender una cuenta se revocan todas sus sesiones
     * (tokens de la app), para que el acceso se corte en el acto.
     */
    protected static function booted(): void
    {
        // Cargo del catálogo: users.position guarda la copia del nombre (reportes, app)
        // y el área se toma del cargo si el colaborador no tiene una.
        static::saving(function (User $user) {
            if (! $user->isDirty('position_id')) {
                return;
            }
            $position = $user->position_id ? Position::withoutGlobalScopes()->find($user->position_id) : null;
            if ($position) {
                $user->position = $position->name;
                $user->department_id ??= $position->department_id;
            } elseif (! $user->isDirty('position')) {
                $user->position = null;
            }
        });

        // Mes y día del cumpleaños (MMDD) para buscar por fecha sin funciones
        // de fecha propias de cada motor de base de datos (índice tenant_id, birth_md)
        static::saving(function (User $user) {
            if ($user->isDirty('birth_date')) {
                $user->birth_md = $user->birth_date ? (int) $user->birth_date->format('nd') : null;
            }
        });

        static::updated(function (User $user) {
            if ($user->wasChanged('status') && $user->status !== 'active') {
                $user->tokens()->delete();
            }
        });
    }

    // =========================================================================
    // RELACIONES
    // =========================================================================

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class, 'employee_branch')
            ->using(EmployeeBranch::class)
            ->withPivot(['is_primary', 'assigned_from', 'assigned_until'])
            ->withTimestamps();
    }

    /** Sucursal principal del empleado (pivot is_primary) */
    public function primaryBranch(): BelongsToMany
    {
        return $this->branches()->wherePivot('is_primary', true);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    /** Rol del sistema que corresponde a users.role */
    /** Rol propio de la empresa ("Jefe de flota"…): define los permisos; users.role sigue siendo el rol base */
    public function customRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'custom_role_id');
    }

    public function employeeShifts(): HasMany
    {
        return $this->hasMany(EmployeeShift::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function payslips(): HasMany
    {
        return $this->hasMany(Payslip::class);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(EmployeeProfile::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function uniformSize(): HasOne
    {
        return $this->hasOne(UniformSize::class);
    }

    public function uniformDeliveries(): HasMany
    {
        return $this->hasMany(UniformDelivery::class);
    }

    // =========================================================================
    // HELPERS DE ROL
    // =========================================================================

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /**
     * Régimen de pago: en planilla o por recibo por honorarios (4.ª categoría). Honorarios = contrato
     * "contractor" (locación de servicios). Las relaciones de personal para inspección salen solo
     * con planilla, salvo que se pida otra cosa.
     */
    public const PAYROLL_REGIMES = ['planilla' => 'En planilla', 'honorarios' => 'Recibo por honorarios'];

    public function isFeeEarner(): bool
    {
        return $this->contract_type === 'contractor';
    }

    /** planilla | honorarios | null (todos) */
    public function scopeRegime($query, ?string $regime)
    {
        return match ($regime) {
            'planilla'   => $query->where(fn ($q) => $q->where('contract_type', '!=', 'contractor')->orWhereNull('contract_type')),
            'honorarios' => $query->where('contract_type', 'contractor'),
            default      => $query,
        };
    }

    /**
     * Cierra sus sesiones del panel (sesiones en base de datos), salvo $exceptId: al cambiar la
     * contraseña o restablecer el acceso, una cookie robada deja de servir. Con otro driver de
     * sesión no hay tabla que limpiar y no hace nada.
     */
    public function endWebSessions(?string $exceptId = null): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return \Illuminate\Support\Facades\DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $this->getKey())
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->delete();
    }

    /** Memoria de permisos por empresa y rol durante el request o job (contenedor "scoped") */
    public const PERMISSION_MEMO = 'permission.slugs';

    /** Tras cambiar permisos de un rol: el resto del request ya los ve */
    public static function forgetPermissionMemo(): void
    {
        app()->forgetInstance(self::PERMISSION_MEMO);
    }

    /**
     * Slugs de permisos del rol del usuario (memoizados por request). Con $tenantId, los que le tocan en esa
     * empresa aunque no sea la activa (avisos, vista global).
     *
     * @return array<int, string>
     */
    public function permissionSlugs(?int $tenantId = null): array
    {
        // Empresa cuyos permisos rigen: la suya, o la que supervisa por acceso asignado (su rol base, con los
        // ajustes que esa empresa hizo a ese rol). Su rol propio ("Operador logístico"…) se define en su empresa y lo
        // lleva tal cual a las empresas que le asignaron; en otra empresa cualquiera no rige
        $tenantId ??= $this->permissionTenantId();
        $own = $this->tenant_id ? (int) $this->tenant_id : null;
        $customId = $this->custom_role_id && $tenantId && ($tenantId === $own || in_array($tenantId, $this->extraTenantIds(), true))
            ? $this->custom_role_id : null;
        $cacheKey = "permission_slugs:{$tenantId}";
        // Mismo rol en la misma empresa = mismos permisos: listas de personas no consultan una vez por fila
        $memo = app(self::PERMISSION_MEMO);
        $memoKey = "{$tenantId}|{$this->role}|{$customId}";
        if (! array_key_exists($cacheKey, $this->permissionCache) && isset($memo[$memoKey])) {
            $this->permissionCache[$cacheKey] = $this->withOwnGrants($memo[$memoKey], $tenantId);
        }
        if (! array_key_exists($cacheKey, $this->permissionCache)) {
            // Rol propio de su empresa: parte de su rol base y aplica sus propias diferencias (las de su empresa)
            [$base, $key, $overridesTenant] = [$this->role, $this->role, $tenantId];
            if ($customId && $own && self::overridesTableReady()) {
                $custom = Role::query()->whereKey($customId)->where('tenant_id', $own)->first(['id', 'slug', 'base_role']);
                if ($custom?->base_role === $this->role) {
                    [$key, $overridesTenant] = [$custom->slug, $own];
                }
            }

            $slugs = Permission::query()
                ->whereHas('roles', fn ($q) => $q->whereNull('tenant_id')->where('slug', $base))
                ->pluck('slug')
                ->all();

            // Lo que la empresa cambió en Configuración › Roles y permisos: estándar + concedidos − quitados
            if ($tenantId && self::overridesTableReady()) {
                $overrides = RolePermissionOverride::withoutGlobalScopes()->where('tenant_id', $overridesTenant)->where('role', $key)
                    ->join('permissions', 'permissions.id', '=', 'role_permission_overrides.permission_id')
                    ->pluck('role_permission_overrides.granted', 'permissions.slug');
                $slugs = array_values(array_unique(array_merge(
                    array_diff($slugs, $overrides->filter(fn ($granted) => ! $granted)->keys()->all()),
                    $overrides->filter()->keys()->all(),
                )));
            }

            $memo[$memoKey] = $slugs;
            $this->permissionCache[$cacheKey] = $this->withOwnGrants($slugs, $tenantId);
        }

        return $this->permissionCache[$cacheKey];
    }

    /** Los de su rol + los que esa empresa le dio a esta persona (Roles y permisos › Por persona); una consulta por empresa */
    private function withOwnGrants(array $slugs, ?int $tenantId): array
    {
        if (! $tenantId || ! (self::$grantsReady ??= \Illuminate\Support\Facades\Schema::hasTable('user_permission_grants'))) {
            return $slugs;
        }
        $memo = app(self::PERMISSION_MEMO);
        $memo["grants|{$tenantId}"] ??= UserPermissionGrant::withoutGlobalScopes()->where('user_permission_grants.tenant_id', $tenantId)
            ->join('permissions', 'permissions.id', '=', 'user_permission_grants.permission_id')->toBase()->get(['user_id', 'slug'])
            ->groupBy('user_id')->map(fn ($rows) => $rows->pluck('slug')->all())->all();

        return array_values(array_unique([...$slugs, ...($memo["grants|{$tenantId}"][$this->id] ?? [])]));
    }

    private static ?bool $grantsReady = null;

    /**
     * Empresas que el Super Admin le asignó para supervisar además de la suya (user_tenant_access).
     * Sigue siendo de su empresa: ahí marca y está su legajo; en las asignadas actúa con su mismo rol.
     */
    public function extraTenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'user_tenant_access')->withTimestamps()->withPivot('granted_by');
    }

    /** ids de las empresas asignadas (activas), memorizados en la instancia */
    public function extraTenantIds(): array
    {
        if (! $this->tenant_id || ! self::accessTableReady()) {
            return [];
        }

        return $this->permissionCache['extra_tenant_ids'] ??= \Illuminate\Support\Facades\DB::table('user_tenant_access')
            ->join('tenants', 'tenants.id', '=', 'user_tenant_access.tenant_id')
            ->where('user_tenant_access.user_id', $this->id)->where('tenants.status', 'active')
            ->where('tenants.id', '!=', $this->tenant_id)
            ->pluck('tenants.id')->map(fn ($id) => (int) $id)->all();
    }

    /** ¿Puede trabajar en el panel en esta empresa? (la suya o una asignada) */
    public function canActInTenant(?int $tenantId): bool
    {
        return $tenantId !== null && ($tenantId === (int) $this->tenant_id || in_array($tenantId, $this->extraTenantIds(), true));
    }

    /** Empresa activa del contexto si es una asignada; si no, la suya */
    private function permissionTenantId(): ?int
    {
        $own = $this->tenant_id ? (int) $this->tenant_id : null;
        $context = app(\App\Modules\Core\Services\TenantContext::class);
        if ($own && $context->resolved() && $context->id() !== $own && in_array($context->id(), $this->extraTenantIds(), true)) {
            return $context->id();
        }

        return $own;
    }

    private static ?bool $accessReady = null;

    private static function accessTableReady(): bool
    {
        return self::$accessReady ??= \Illuminate\Support\Facades\Schema::hasTable('user_tenant_access');
    }

    /** En un despliegue el código nuevo responde antes de migrar: sin la tabla, rige el estándar */
    private static ?bool $overridesReady = null;

    private static function overridesTableReady(): bool
    {
        return self::$overridesReady ??= \Illuminate\Support\Facades\Schema::hasTable('role_permission_overrides');
    }

    /**
     * Verifica si el usuario tiene un permiso. El super admin tiene todos.
     */
    public function hasPermission(string $permission): bool
    {
        return $this->isSuperAdmin() || in_array($permission, $this->permissionSlugs(), true);
    }

    public function roleRank(): int
    {
        return self::ROLE_RANKS[$this->role] ?? 0;
    }

    /**
     * Puede dar este rol a otra persona: el administrador hasta su mismo
     * rango, el resto solo rangos inferiores (RRHH no crea administradores).
     */
    public function canAssignRole(string $role): bool
    {
        $target = self::ROLE_RANKS[$role] ?? PHP_INT_MAX;

        if ($role === 'super_admin') {
            return $this->isSuperAdmin();
        }

        return $this->roleRank() >= self::ROLE_RANKS['company_admin']
            ? $target <= $this->roleRank()
            : $target < $this->roleRank();
    }

    /** Puede editar, desactivar o ver datos sensibles de este usuario */
    public function canManage(User $other): bool
    {
        return $this->id === $other->id || $this->canAssignRole($other->role);
    }

    /**
     * Cierra el flujo de "olvidé mi contraseña": guarda la nueva, quita la
     * contraseña temporal y el bloqueo, y cierra la sesión en todos los dispositivos.
     */
    public function completePasswordReset(string $password): void
    {
        $this->forceFill([
            'password'              => $password,
            'remember_token'        => Str::random(60),
            'must_change_password'  => false,
            'temp_password_expires_at' => null,
            'failed_login_attempts' => 0,
            'locked_until'          => null,
        ])->save();

        $this->tokens()->delete();

        event(new PasswordReset($this));
    }

    /** La contraseña temporal venció sin cambiarse: solo RRHH puede restablecer el acceso */
    public function temporaryPasswordExpired(): bool
    {
        return $this->must_change_password
            && $this->temp_password_expires_at !== null
            && $this->temp_password_expires_at->isPast();
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    /**
     * Nombre completo del usuario.
     */
    /**
     * Guarda el token de push de este celular. Un teléfono tiene un solo token:
     * si antes lo usaba otra cuenta (otro colaborador inició sesión en el mismo
     * equipo), se le quita para que sus avisos no lleguen a quien no son.
     */
    public function registerFcmToken(string $token): void
    {
        static::withoutGlobalScopes()
            ->where('fcm_token', $token)
            ->whereKeyNot($this->getKey())
            ->update(['fcm_token' => null, 'fcm_token_updated_at' => null]);

        $this->forceFill(['fcm_token' => $token, 'fcm_token_updated_at' => now()])->save();
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    // =========================================================================
    // SCOPES
    // =========================================================================

    /** Filtra empleados activos del tenant actual */
    /** Limitado a una zona o a una sede (supervisor zonal, administrador de agencia) */
    public function isOrgScoped(): bool
    {
        return in_array($this->scope_type, [self::SCOPE_ZONE, self::SCOPE_BRANCH], true);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function jobPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'position_id');
    }

    /** Cargo con «Control por viajes» (choferes): no marca; sus días trabajados salen de la Bitácora de viajes */
    public function isTripControlled(): bool
    {
        return (bool) $this->jobPosition?->trip_control;
    }

    private static ?bool $tripColumnReady = null;

    /** El deploy actualiza el código antes de migrar: sin la columna todavía, nadie es chofer por viajes */
    private static function tripColumnReady(): bool
    {
        return self::$tripColumnReady ??= \Illuminate\Support\Facades\Schema::hasColumn('positions', 'trip_control');
    }

    /** Solo quienes tienen cargo con «Control por viajes» */
    public function scopeTripControlled($query)
    {
        if (! self::tripColumnReady()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('users.position_id', fn ($s) => $s->select('id')->from('positions')->where('trip_control', true));
    }

    /** Sin «Control por viajes»: el personal al que se le cuentan faltas, tardanzas y horas por marcación */
    public function scopeTimeTracked($query)
    {
        if (! self::tripColumnReady()) {
            return $query;
        }

        return $query->where(fn ($q) => $q->whereNull('users.position_id')
            ->orWhereNotIn('users.position_id', fn ($s) => $s->select('id')->from('positions')->where('trip_control', true)));
    }

    public function assignedZone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'scope_zone_id');
    }

    public function assignedBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'scope_branch_id');
    }

    /** "Zona Norte", "Sede Laredo" o "Toda la empresa" */
    public function scopeLabel(): string
    {
        return match ($this->scope_type) {
            self::SCOPE_ZONE   => 'Zona: ' . ($this->assignedZone?->name ?? 'sin asignar'),
            self::SCOPE_BRANCH => 'Sede: ' . (Branch::withoutGlobalScopes()->find($this->scope_branch_id)?->name ?? 'sin asignar'),
            default            => self::SCOPES[self::SCOPE_GLOBAL],
        };
    }

    /** Ve la asistencia de toda la empresa (RRHH, admin) o solo la de su equipo (supervisor) */
    public function seesAllAttendance(): bool
    {
        return $this->hasPermission('attendance.view_all');
    }

    /**
     * Equipo de un supervisor: colaboradores asignados a las sucursales a su cargo
     * (Branch::scopeSupervisedBy: las que supervisa y las que no tienen supervisor).
     * Misma regla que la API, Aprobaciones y los avisos.
     */
    public function scopeSupervisedBy($query, User $supervisor)
    {
        return $query->where('users.id', '!=', $supervisor->id)
            ->whereHas('branches', fn ($q) => $q->supervisedBy($supervisor));
    }

    /** Usuarios cuya asistencia puede ver $viewer: todos o solo su equipo */
    public function scopeVisibleTo($query, User $viewer)
    {
        // Con alcance de zona o sede, BranchScope ya dejó solo a los colaboradores de su territorio
        return $viewer->seesAllAttendance() || $viewer->isOrgScoped() ? $query : $query->supervisedBy($viewer);
    }

    /**
     * Personal que marca asistencia: quien tiene el permiso attendance.mark ("Marcar asistencia"),
     * con lo que cada empresa ajustó en Configuración › Roles y permisos (también en sus roles
     * propios). Por defecto marcan todos menos Gerencia. Fuente única para turnos, calendario,
     * faltas, reportes de horas, contingencia y públicos de comunicados/capacitaciones; es la
     * misma regla que autoriza las rutas de marcación (permission:attendance.mark).
     */
    public function scopeClocking($query)
    {
        // Todo en la misma consulta (sin consultas extra): roles del sistema con el permiso. El Super Admin
        // de la plataforma tiene todos los permisos pero no es personal de ninguna empresa.
        $roles = fn ($q) => $q->select('roles.slug')->from('roles')
            ->join('permission_role', 'permission_role.role_id', '=', 'roles.id')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->whereNull('roles.tenant_id')->where('roles.slug', '!=', 'super_admin')
            ->where('permissions.slug', 'attendance.mark');
        if (! self::overridesTableReady()) {
            return $query->whereIn('users.role', $roles);
        }

        // Clave de los ajustes de la empresa: el rol propio (si se basa en su rol) o el rol del sistema
        $key = 'COALESCE((SELECT r.slug FROM roles r WHERE r.id = users.custom_role_id AND r.tenant_id = users.tenant_id AND r.base_role = users.role), users.role)';
        $override = 'EXISTS (SELECT 1 FROM role_permission_overrides o JOIN permissions p ON p.id = o.permission_id'
            . " WHERE p.slug = 'attendance.mark' AND o.tenant_id = users.tenant_id AND o.granted = ? AND o.role = {$key})";

        return $query->where(fn ($q) => $q
            ->where(fn ($std) => $std->whereIn('users.role', $roles)->whereRaw("NOT {$override}", [false]))
            ->orWhereRaw($override, [true]));
    }

    /** Marca asistencia (mismo criterio que scopeClocking; el Super Admin de la plataforma no) */
    public function clocks(): bool
    {
        return ! $this->isSuperAdmin() && $this->hasPermission('attendance.mark');
    }

    /**
     * Equipo de $viewer para la app: personal activo que marca visible para él,
     * sin incluirse a sí mismo. Lo usan GET /api/supervisor/team y /api/supervisor/attendance/live.
     */
    public function scopeTeamOf($query, User $viewer, bool $activeOnly = true)
    {
        return $query->visibleTo($viewer)
            ->where('users.id', '!=', $viewer->id)
            ->clocking()
            ->when($activeOnly, fn ($q) => $q->where('users.status', 'active'));
    }

    public function scopeActiveEmployees($query)
    {
        return $query->where('role', 'employee')
            ->where('status', 'active');
    }
}
