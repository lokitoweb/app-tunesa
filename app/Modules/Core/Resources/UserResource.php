<?php

namespace App\Modules\Core\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * UserResource — Formatea la respuesta del usuario autenticado.
 * Oculta campos sensibles y normaliza los datos para la app móvil.
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'full_name'      => $this->full_name,
            'first_name'     => $this->first_name,
            'last_name'      => $this->last_name,
            'email'          => $this->email,
            'role'           => $this->role,
            'status'         => $this->status,
            'must_change_password' => (bool) $this->must_change_password,
            'onboarding_status'    => $this->onboarding_status ?? 'approved',
            'employee_code'  => $this->employee_code,
            'position'       => $this->position,
            'position_id'    => $this->position_id,
            'department'     => $this->department,
            'phone'          => $this->phone,
            'avatar_url'     => $this->avatar_path
                ? asset('storage/' . $this->avatar_path)
                : null,
            'hire_date'      => $this->hire_date?->toDateString(),
            'contract_type'  => $this->contract_type,

            // Datos del tenant (empresa)
            'company'        => $this->when($this->tenant, [
                'id'           => $this->tenant?->id,
                'name'         => $this->tenant?->company_name,
                'slug'         => $this->tenant?->slug,
                'timezone'     => $this->tenant?->timezone,
                'currency'     => $this->tenant?->currency,
            ]),

            // Permisos de su rol (matriz de RolesAndPermissionsSeeder)
            'permissions'    => [
                'can_view_dashboard'    => $this->resource->hasPermission('dashboard.view'),
                'can_manage_employees'  => $this->resource->hasPermission('users.manage'),
                'can_manage_shifts'     => $this->resource->hasPermission('shifts.manage'),
                'can_upload_payslips'   => $this->resource->hasPermission('payslips.manage'),
                'can_approve_requests'  => $this->resource->hasPermission('leave.approve_team') || $this->resource->hasPermission('leave.approve_all'),
                'can_view_all_tenants'  => $this->role === 'super_admin',
                'attendance.view_team'  => $this->resource->hasPermission('attendance.view_team'),
                // Marca asistencia (por defecto todos menos Gerencia; Configuración › Roles y permisos)
                'can_mark_attendance'   => $this->resource->clocks(),
                // Entrada y salida sin selfie, solo GPS (Roles y permisos: «Marcar entrada y salida sin selfie»)
                'can_mark_without_selfie' => $this->resource->hasPermission('attendance.mark_without_selfie'),
                // Pedir requerimientos desde la app (módulo Compras activo y permiso de su rol)
                'can_create_requisitions' => $this->tenant && \App\Modules\ModuleRegistry::enabledFor($this->tenant, 'Finance') && $this->resource->hasPermission('requisitions.app'),
                // Firma APP: apoderado designado (en su empresa o en otra que tiene asignada) que autoriza órdenes de pago
                'can_authorize_payments' => $this->tenant_id && \App\Modules\Finance\Models\Signatory::authorizableTenantIds($this->resource) !== [],
            ],
        ];
    }
}
