<?php

namespace Database\Seeders;

use App\Modules\Core\Models\Permission;
use App\Modules\Core\Models\Role;
use Illuminate\Database\Seeder;

/**
 * RolesAndPermissionsSeeder
 *
 * Crea los roles del sistema (Role::ALL) y su matriz de permisos. Es idempotente:
 * se puede volver a ejecutar tras agregar permisos nuevos.
 *
 *   php artisan db:seed --class=RolesAndPermissionsSeeder
 */
class RolesAndPermissionsSeeder extends Seeder
{
    /** slug => [nombre, grupo] */
    public const PERMISSIONS = [
        // Plataforma
        'tenants.manage'         => ['Administrar empresas (plataforma)', 'tenants'],
        'tenants.branding'       => ['Editar marca blanca de la empresa', 'tenants'],
        'roles.view'             => ['Ver roles y permisos', 'roles'],
        'roles.manage'           => ['Personalizar los permisos de cada rol en la empresa', 'roles'],

        // Personas y estructura
        'users.view'             => ['Ver colaboradores', 'users'],
        'users.manage'           => ['Crear y editar colaboradores', 'users'],
        // Solo el Super Admin lo otorga a otros roles (RolePermissions::SUPER_ADMIN_ONLY)
        'employees.transfer'     => ['Trasladar colaboradores a otra empresa del grupo', 'users'],
        // Solo el Super Admin por defecto; él puede darlo a otros roles (RolePermissions::SUPER_ADMIN_ONLY)
        'employees.delete'       => ['Eliminar colaboradores registrados por error (con todo lo suyo)', 'users'],
        'branches.view'          => ['Ver sucursales y geocercas', 'branches'],
        'branches.manage'        => ['Crear y editar sucursales y geocercas', 'branches'],

        // Turnos
        'shifts.view_own'        => ['Ver mis turnos', 'shifts'],
        'shifts.view'            => ['Ver turnos de la empresa', 'shifts'],
        'shifts.manage'          => ['Crear y editar turnos', 'shifts'],
        'shifts.assign'          => ['Asignar turnos a colaboradores', 'shifts'],
        'shifts.program'         => ['Programar horarios en el calendario (su agencia)', 'shifts'],
        'shifts.program_own'     => ['Programar su propio horario', 'shifts'],

        // Asistencia
        'attendance.mark'        => ['Marcar asistencia (selfie + GPS)', 'attendance'],
        // Con «Selfie obligatoria al marcar» encendida, este permiso la quita a los roles que lo tengan (el GPS se valida igual)
        'attendance.mark_without_selfie' => ['Marcar entrada y salida sin selfie (solo GPS)', 'attendance'],
        'attendance.view_own'    => ['Ver mi historial de asistencia', 'attendance'],
        'attendance.view_team'   => ['Ver asistencia de mi equipo', 'attendance'],
        'attendance.view_all'    => ['Ver asistencia de toda la empresa', 'attendance'],
        'attendance.review'      => ['Aprobar o rechazar justificaciones', 'attendance'],
        'attendance.authorize_offshift' => ['Autorizar marcación fuera de turno (días sin programación)', 'attendance'],
        'attendance.edit'        => ['Corregir marcaciones a mano (con motivo)', 'attendance'],
        'attendance.edit_own'    => ['Corregir sus propias marcaciones (con motivo)', 'attendance'],
        'attendance.contingency' => ['Activar el plan de contingencia (marcar desde Mi espacio sin la app)', 'attendance'],
        'attendance.web_punch'   => ['Marcar desde la web (Mi espacio) sin plan de contingencia', 'attendance'],
        'attendance.trips'       => ['Registrar la bitácora de viajes de choferes (ida y vuelta)', 'attendance'],

        // Dashboard y reportes
        'dashboard.view'         => ['Ver dashboard y mapa en tiempo real', 'dashboard'],
        'reports.view'           => ['Ver reportes', 'reports'],
        'reports.export'         => ['Exportar reportes', 'reports'],

        // Solicitudes
        'leave.request'          => ['Solicitar vacaciones, permisos y licencias', 'leave'],
        'leave.approve_team'     => ['Aprobar solicitudes de mi equipo', 'leave'],
        'leave.approve_all'      => ['Aprobar solicitudes de toda la empresa', 'leave'],

        // Nómina
        'payslips.view_own'      => ['Ver y descargar mis boletas', 'payslips'],
        'payslips.manage'        => ['Subir, publicar y eliminar boletas', 'payslips'],
        'payroll.export'         => ['Exportar consolidado para planilla (incluye cuentas)', 'payslips'],

        // Legajo, ficha laboral y dotación (Fase 3)
        'profile.manage_own'      => ['Gestionar mi legajo, datos de pago y tallas', 'profiles'],
        'portal.access'           => ['Entrar a Mi espacio por la web (mi asistencia, perfil y boletas)', 'profiles'],
        'profiles.manage'         => ['Editar fichas laborales (régimen, CTS, cuentas)', 'profiles'],
        'profiles.view_sensitive' => ['Ver números de cuenta completos', 'profiles'],
        'documents.review'        => ['Revisar y aprobar documentos del legajo', 'profiles'],
        'uniforms.manage'         => ['Gestionar tallas y entregas de dotación', 'profiles'],
        'expirations.view'        => ['Ver vencimientos (legajo, contratos, capacitaciones, vehículos)', 'profiles'],
        'expirations.manage'      => ['Configurar a quién se avisan los vencimientos (correo y Telegram)', 'profiles'],
        'labor_regimes.manage'    => ['Configurar los regímenes laborales (vacaciones, gratificación, CTS, indemnización)', 'profiles'],
        'settlements.manage'      => ['Registrar ceses y calcular la liquidación de beneficios sociales', 'profiles'],
        'cts_deposits.manage'     => ['Calcular y registrar los depósitos de CTS de mayo y noviembre', 'profiles'],
        'company.configure'       => ['Configurar qué ve el colaborador en la app', 'tenants'],
        'audit.view'              => ['Ver la bitácora de auditoría', 'tenants'],

        // Capacitaciones
        'training.view_own'       => ['Ver y completar mis capacitaciones', 'training'],
        'training.manage'         => ['Crear capacitaciones, asignarlas y ver el avance', 'training'],
        'training.unlock'         => ['Dar intentos extra en cuestionarios bloqueados', 'training'],

        // Beneficios, cumpleaños y documentos de la empresa
        'benefits.view_own'       => ['Ver los beneficios de la empresa en la app', 'benefits'],
        'benefits.manage'         => ['Crear y publicar beneficios para el personal', 'benefits'],
        'birthdays.view'          => ['Ver los cumpleaños del personal en la app', 'birthdays'],
        'birthdays.manage'        => ['Ver el calendario de cumpleaños en el panel', 'birthdays'],
        'company_docs.view_own'   => ['Leer los documentos de la empresa en la app', 'company_docs'],
        'company_docs.manage'     => ['Subir documentos de la empresa y ver quién los leyó', 'company_docs'],
        'announcements.view_own'  => ['Recibir y leer los comunicados de RR. HH. en la app', 'announcements'],
        'announcements.manage'    => ['Enviar comunicados (toda la empresa, sede, área o persona)', 'announcements'],

        // Incorporación (onboarding)
        'onboarding.review'       => ['Revisar y aprobar la incorporación de colaboradores', 'onboarding'],
        'onboarding.manage'       => ['Configurar las etapas de incorporación', 'onboarding'],

        // Canal ético
        'ethics.investigate'      => ['Ver e investigar las denuncias del canal ético', 'ethics'],
        'ethics.view_identity'    => ['Ver quién envió una denuncia desde la app (fines legales)', 'ethics'],

        // Compras y tesorería (migrado del ERP de escritorio)
        'suppliers.view'          => ['Ver proveedores y sus cuentas', 'finance'],
        'suppliers.manage'        => ['Crear y editar proveedores y cuentas bancarias', 'finance'],
        'requisitions.create'     => ['Registrar requerimientos', 'finance'],
        // El Colaborador no lo trae: cada empresa lo activa en Roles y permisos
        'requisitions.app'        => ['Pedir requerimientos desde la app', 'finance'],
        'requisitions.view_all'   => ['Ver los requerimientos de toda la empresa', 'finance'],
        'requisitions.approve'    => ['Aprobar o rechazar requerimientos', 'finance'],
        'purchasing.manage'       => ['Cotizaciones, órdenes de compra y de servicio', 'finance'],
        'treasury.view'           => ['Ver programación de pagos, cuotas y flujo de caja', 'finance'],
        'treasury.pay'            => ['Programar, pagar y cancelar cuotas', 'finance'],
        'bank.reconcile'          => ['Conciliación bancaria: subir extractos y conciliar', 'finance'],
        'fixed_costs.manage'      => ['Gestionar costos fijos y caja chica', 'finance'],
        'company.document_code'   => ['Editar la abreviatura de la empresa en los correlativos (RQ/OC)', 'finance'],
        'fleet.manage'            => ['Registrar y editar los vehículos de la empresa', 'finance'],
        'inventory.manage'        => ['Almacén: recibir OC, entradas, salidas y kardex', 'finance'],
        'assets.manage'           => ['Activos fijos: registrar, editar y trasladar entre sedes', 'finance'],
        'assets.receive'          => ['Activos fijos: ver los de sus sedes y confirmar los traslados que llegan', 'finance'],
        'fuel.manage'             => ['Registrar cargas de combustible por vehículo', 'finance'],
        'signatories.manage'      => ['Designar apoderados, sus firmas y quién autoriza pagos', 'finance'],
        // Con responsables designados por área (Autorizar caja chica), solo ellos autorizan
        'petty_cash.authorize'    => ['Autorizar o rechazar la caja chica importada', 'finance'],
        'payroll.payments'        => ['Preparar la planilla y programar los pagos de RRHH', 'payslips'],
        'payroll.cut'             => ['Hacer el corte de la planilla, reabrirlo y generar los pagos', 'payslips'],
    ];

    /** Permisos de compras y tesorería, para restarlos de los roles con '*' */
    public const FINANCE = [
        'suppliers.view', 'suppliers.manage', 'requisitions.create', 'requisitions.app', 'requisitions.view_all', 'requisitions.approve',
        'purchasing.manage', 'treasury.view', 'treasury.pay', 'bank.reconcile', 'fixed_costs.manage', 'petty_cash.authorize',
    ];

    /** slug del rol => [nombre, descripción, permisos ('*' = todos)] */
    public const ROLES = [
        Role::SUPER_ADMIN => [
            'Super Admin',
            'Operador de la plataforma. Acceso a todas las empresas.',
            ['*'],
        ],
        Role::COMPANY_ADMIN => [
            'Administrador de Empresa',
            'Dueño de la cuenta de la empresa. Acceso total dentro de su empresa.',
            // El traslado entre empresas es de RR. HH. y del Super Admin, no del administrador de una empresa
            ['*', '-tenants.manage', '-employees.transfer', '-employees.delete'],
        ],
        Role::HR_MANAGER => [
            'Recursos Humanos',
            'Gestiona colaboradores, turnos, solicitudes y nómina.',
            ['*', '-tenants.manage', '-tenants.branding', '-company.configure', '-audit.view', '-roles.manage',
                '-suppliers.manage', '-requisitions.view_all', '-requisitions.approve', '-purchasing.manage',
                '-treasury.view', '-treasury.pay', '-bank.reconcile', '-fixed_costs.manage', '-petty_cash.authorize',
                '-fleet.manage', '-inventory.manage', '-assets.manage', '-assets.receive', '-fuel.manage', '-signatories.manage', '-employees.delete'],
        ],
        Role::MANAGER => [
            'Gerencia',
            'Ve indicadores, reportes y asistencia de toda la empresa; aprueba solicitudes. No edita datos.',
            [
                'users.view', 'branches.view', 'shifts.view', 'shifts.view_own',
                // Gerencia no marca asistencia (Configuración › Roles y permisos puede activarlo por empresa)
                'attendance.view_own', 'attendance.view_team', 'attendance.view_all', 'attendance.edit', 'attendance.authorize_offshift', 'attendance.web_punch', 'attendance.trips',
                'attendance.mark_without_selfie',
                'dashboard.view', 'reports.view', 'reports.export', 'expirations.view',
                'leave.request', 'leave.approve_team', 'leave.approve_all',
                'suppliers.view', 'requisitions.create', 'requisitions.app', 'requisitions.view_all', 'requisitions.approve', 'petty_cash.authorize', 'treasury.view',
                'payslips.view_own', 'profile.manage_own', 'training.view_own',
                'benefits.view_own', 'birthdays.view', 'company_docs.view_own', 'announcements.view_own',
            ],
        ],
        Role::ACCOUNTANT => [
            'Contabilidad',
            'Boletas de pago, cruce con planilla y reportes de horas, tardanzas y horas extra.',
            [
                'users.view', 'branches.view', 'attendance.view_all',
                'attendance.mark', 'attendance.web_punch', 'attendance.mark_without_selfie', 'attendance.view_own', 'shifts.view_own',
                'dashboard.view', 'reports.view', 'reports.export',
                'payslips.manage', 'payroll.export',
                ...self::FINANCE, 'company.document_code', 'fleet.manage', 'inventory.manage', 'assets.manage', 'fuel.manage',
                'payroll.payments', // prepara la planilla; el corte y la reapertura son de RR. HH.
                'leave.request', 'payslips.view_own', 'profile.manage_own', 'training.view_own',
                'benefits.view_own', 'birthdays.view', 'company_docs.view_own', 'announcements.view_own',
            ],
        ],
        Role::SUPERVISOR => [
            'Supervisor',
            'Supervisa la asistencia y solicitudes de su equipo.',
            [
                'users.view', 'branches.view', 'shifts.view', 'shifts.view_own', 'shifts.program', 'shifts.program_own',
                'attendance.mark', 'attendance.web_punch', 'attendance.mark_without_selfie', 'attendance.view_own', 'attendance.view_team', 'attendance.edit', 'attendance.authorize_offshift', 'attendance.trips',
                'dashboard.view', 'reports.view',
                'leave.request', 'leave.approve_team',
                'payslips.view_own', 'profile.manage_own', 'training.view_own',
                'benefits.view_own', 'birthdays.view', 'company_docs.view_own', 'announcements.view_own',
                'suppliers.view', 'requisitions.create', 'requisitions.app', 'assets.receive',
            ],
        ],
        Role::LOGISTICS => [
            'Logística',
            'Proveedores, productos, requerimientos, cotizaciones y órdenes de compra/servicio.',
            [
                'suppliers.view', 'suppliers.manage', 'requisitions.create', 'requisitions.app', 'requisitions.view_all', 'purchasing.manage',
                'fleet.manage', 'inventory.manage', 'assets.manage', 'fuel.manage',
                'dashboard.view', 'attendance.mark', 'attendance.view_own', 'shifts.view_own',
                'leave.request', 'payslips.view_own', 'profile.manage_own', 'training.view_own',
                'benefits.view_own', 'birthdays.view', 'company_docs.view_own', 'announcements.view_own',
            ],
        ],
        // Tesorería: lo financiero que ya existe (programar y pagar cuotas, caja chica, costos fijos, flujo de caja,
        // conciliación bancaria y reportes de finanzas). No aprueba requerimientos ni autoriza caja chica ni pagos:
        // quien paga no se autoriza a sí mismo (autorizar pagos es de los apoderados designados).
        Role::TREASURY => [
            'Tesorería',
            'Programación y pago de cuotas, caja chica, costos fijos, flujo de caja, conciliación bancaria y reportes de finanzas.',
            [
                'treasury.view', 'treasury.pay', 'bank.reconcile', 'fixed_costs.manage',
                // Abre la orden desde Tesorería (factura, detracción) y ve las cuentas del proveedor al pagar
                'requisitions.create', 'requisitions.view_all', 'suppliers.view',
                'dashboard.view', 'attendance.mark', 'attendance.view_own', 'shifts.view_own',
                'leave.request', 'payslips.view_own', 'profile.manage_own', 'training.view_own',
                'benefits.view_own', 'birthdays.view', 'company_docs.view_own', 'announcements.view_own',
            ],
        ],
        Role::EMPLOYEE => [
            'Colaborador',
            'Marca asistencia, consulta turnos, solicitudes y boletas.',
            [
                'shifts.view_own', 'attendance.mark', 'attendance.view_own',
                'leave.request', 'payslips.view_own', 'profile.manage_own', 'training.view_own',
                'benefits.view_own', 'birthdays.view', 'company_docs.view_own', 'announcements.view_own',
                'portal.access',
            ],
        ],
    ];

    public function run(): void
    {
        $permissionIds = [];
        foreach (self::PERMISSIONS as $slug => [$name, $group]) {
            $permissionIds[$slug] = Permission::updateOrCreate(
                ['slug' => $slug],
                ['name' => $name, 'group' => $group],
            )->id;
        }

        foreach (self::ROLES as $slug => [$name, $description, $grants]) {
            $role = Role::updateOrCreate(
                ['tenant_id' => null, 'slug' => $slug],
                ['name' => $name, 'description' => $description, 'is_system' => true],
            );

            $role->permissions()->sync(
                array_values(array_intersect_key($permissionIds, array_flip(self::expand($grants))))
            );
        }
        \App\Modules\Core\Models\User::forgetPermissionMemo();

        $this->command?->info('✅ Roles y permisos: ' . count(self::ROLES) . ' roles, ' . count(self::PERMISSIONS) . ' permisos');
    }

    /**
     * Expande '*' (todos) y '-slug' (quitar) a una lista de slugs.
     *
     * @return array<int, string>
     */
    public static function expand(array $grants): array
    {
        $slugs = in_array('*', $grants, true) ? array_keys(self::PERMISSIONS) : [];

        foreach ($grants as $grant) {
            if ($grant === '*') {
                continue;
            }
            if (str_starts_with($grant, '-')) {
                $slugs = array_diff($slugs, [substr($grant, 1)]);
            } else {
                $slugs[] = $grant;
            }
        }

        return array_values(array_unique($slugs));
    }
}
