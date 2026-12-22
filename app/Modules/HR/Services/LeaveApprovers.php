<?php

namespace App\Modules\HR\Services;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\Scopes\TenantScope;
use App\Modules\Core\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quién revisa las solicitudes de un colaborador (permisos, vacaciones, licencias y horas extra).
 * Fuente única para los avisos y para el texto «Revisa: …» del panel y la app.
 *
 * Solo cuenta quien tiene hoy el permiso de aprobar en esa empresa (Configuración › Roles y permisos):
 * jefe de área y supervisores de sus sedes, más RR. HH.; si nadie de RR. HH. puede, los administradores.
 */
class LeaveApprovers
{
    /** Columnas de una persona que hacen falta para saber si puede aprobar */
    public const COLUMNS = 'users.id,users.first_name,users.last_name,users.tenant_id,users.role,users.custom_role_id,users.status';

    /** Destinatarios de los avisos. Nunca el propio solicitante */
    public function for(int $tenantId, int $employeeId): Collection
    {
        // Todos los supervisores asignados a las sedes del colaborador (uno o varios por sede)
        $branchIds = Branch::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->whereHas('employees', fn ($q) => $q->where('users.id', $employeeId))
            ->pluck('id');
        $bossIds = DB::table('branch_supervisors')->whereIn('branch_id', $branchIds)->pluck('user_id');

        // Jefe inmediato: el jefe del área del colaborador
        $departmentId = User::withoutGlobalScope(TenantScope::class)->whereKey($employeeId)->value('department_id');
        if ($departmentId && ($headId = Department::withoutGlobalScopes()->whereKey($departmentId)->value('head_id'))) {
            $bossIds->push($headId);
        }

        return User::withoutGlobalScope(TenantScope::class)->whereIn('id', $bossIds->unique())->get()
            ->filter(fn (User $u) => self::canReviewTeam($u, $tenantId))
            ->merge($this->office($tenantId)[1])
            ->reject(fn (User $u) => $u->id === $employeeId)
            ->unique('id')->values();
    }

    /** Jefe de área o supervisor: activo, con acceso a la empresa y con el permiso de aprobar en ella */
    public static function canReviewTeam(User $user, int $tenantId): bool
    {
        return $user->status === 'active' && $user->canActInTenant($tenantId)
            && array_intersect(['leave.approve_all', 'leave.approve_team'], $user->permissionSlugs($tenantId)) !== [];
    }

    /** «RR. HH.» o «Administración», según quién puede aprobar hoy en la empresa */
    public function officeLabel(int $tenantId): string
    {
        // Mismo memo por petición que los permisos: una lista de solicitudes no consulta una vez por fila
        $memo = app(User::PERMISSION_MEMO);

        return $memo["leave_office|{$tenantId}"] ??= $this->office($tenantId)[0];
    }

    /** @return array{0: string, 1: Collection<int, User>} */
    private function office(int $tenantId): array
    {
        $users = fn (string $role) => User::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)->where('status', 'active')->where('role', $role)->get();

        // «Mi equipo» le alcanza a RR. HH. si ve a toda la empresa (o su zona o sede)
        $hr = $users('hr_manager')->filter(function (User $u) use ($tenantId) {
            $slugs = $u->permissionSlugs($tenantId);

            return in_array('leave.approve_all', $slugs, true)
                || (in_array('leave.approve_team', $slugs, true) && ($u->isOrgScoped() || in_array('attendance.view_all', $slugs, true)));
        });
        if ($hr->isNotEmpty()) {
            return ['RR. HH.', $hr];
        }
        $admins = $users('company_admin');

        return [$admins->isNotEmpty() ? 'Administración' : 'RR. HH.', $admins];
    }
}
