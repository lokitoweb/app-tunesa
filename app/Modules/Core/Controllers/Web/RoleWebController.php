<?php

namespace App\Modules\Core\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Services\RolePermissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configuración › Roles y permisos: cada empresa ajusta qué puede hacer cada rol, sobre el estándar.
 * Solo módulos activos de la empresa; el Administrador de empresa y el Super Admin no se editan.
 */
class RoleWebController extends Controller
{
    public function __construct(private readonly RolePermissions $roles, private readonly AuditLogger $audit) {}

    public function index(): Response|RedirectResponse
    {
        // Vista global del Super Admin: los roles son de cada empresa, se elige una y se vuelve aquí
        if (! current_tenant_id_or_null()) {
            return redirect()->to(\App\Modules\Core\Middleware\SetWebTenant::chooserUrl('/settings/roles'));
        }
        $tenant = $this->tenant();
        $standard = $this->roles->standard($tenant);
        $system = collect(RolePermissions::EDITABLE)->map(fn ($role) => [
            'slug' => $role, 'name' => RolesAndPermissionsSeeder::ROLES[$role][0], 'description' => RolesAndPermissionsSeeder::ROLES[$role][1],
            'custom' => false,
        ]);
        $custom = $this->roles->customRoles($tenant)->map(fn ($r) => [
            'slug' => $r->slug, 'name' => $r->name, 'custom' => true, 'users' => (int) $r->users_count,
            'description' => $r->description ?: 'Basado en ' . RolesAndPermissionsSeeder::ROLES[$r->base_role][0] . '.',
            'base' => RolesAndPermissionsSeeder::ROLES[$r->base_role][0],
        ]);

        return Inertia::render('Core/Pages/Roles/Index', [
            'roles'     => $system->concat($custom)->values(),
            'bases'     => $system->map(fn ($r) => ['slug' => $r['slug'], 'name' => $r['name']])->values(),
            'groups'    => collect($this->roles->grantable($tenant, request()->user()))->map(fn ($permissions, $group) => [
                'key' => $group, 'label' => RolePermissions::GROUP_LABELS[$group] ?? ucfirst($group), 'permissions' => $permissions,
            ])->values(),
            'effective' => $this->roles->effective($tenant),
            'standard'  => $standard,
            'company'   => $tenant->company_name,
            'people'    => $this->people($tenant, $custom->keyBy('slug')),
        ]);
    }

    /** Rol propio de la empresa, basado en uno del sistema */
    public function store(Request $request): RedirectResponse
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'name'        => ['required', 'string', 'max:60'],
            'base_role'   => ['required', 'in:' . implode(',', RolePermissions::EDITABLE)],
            'description' => ['nullable', 'string', 'max:200'],
        ], [], ['name' => 'el nombre', 'base_role' => 'el rol base']);

        $role = $this->roles->createCustom($tenant, $data['name'], $data['base_role'], $data['description'] ?? null);
        $this->audit->log('roles.created', null, ['role' => $role->slug, 'name' => $role->name, 'base' => $role->base_role]);

        return back()->with('success', "Rol «{$role->name}» creado con los permisos de su rol base: ajústalos y asígnalo en Colaboradores.");
    }

    /** Permisos extra de una persona en esta empresa, sin cambiarle el rol */
    public function updatePerson(Request $request, int $user): RedirectResponse
    {
        $tenant = $this->tenant();
        $data = $request->validate(['permissions' => ['present', 'array'], 'permissions.*' => ['string', 'max:100']]);
        $person = $this->roles->people($tenant)->firstWhere('id', $user) ?? abort(404);
        $diff = $this->roles->savePerson($tenant, $person, $data['permissions'], $request->user());
        if ($diff['added'] || $diff['removed']) {
            $this->audit->log('roles.person_updated', $person, ['name' => $person->full_name, 'added' => $diff['added'], 'removed' => $diff['removed']]);
        }

        return back()->with('success', "Permisos de {$person->full_name} guardados. Rigen desde su próxima pantalla.");
    }

    /** Personas con su rol en esta empresa (el rol propio solo existe en la suya) y lo que se les sumó */
    private function people(Tenant $tenant, \Illuminate\Support\Collection $custom): \Illuminate\Support\Collection
    {
        $grants = $this->roles->grants($tenant);
        $own = \App\Modules\Core\Models\Role::whereIn('slug', $custom->keys())->where('tenant_id', $tenant->id)->pluck('slug', 'id');

        return $this->roles->people($tenant)->map(function ($u) use ($tenant, $custom, $grants, $own) {
            $slug = (int) $u->tenant_id === $tenant->id ? ($own[$u->custom_role_id] ?? $u->role) : $u->role;

            return ['id' => $u->id, 'name' => $u->full_name, 'role' => $slug, 'extra' => $grants[$u->id] ?? [],
                'role_name' => $custom[$slug]['name'] ?? RolesAndPermissionsSeeder::ROLES[$slug][0]];
        })->values();
    }

    public function destroy(string $role): RedirectResponse
    {
        $this->roles->deleteCustom($this->tenant(), $role);
        $this->audit->log('roles.deleted', null, ['role' => $role]);

        return back()->with('success', 'Rol eliminado.');
    }

    public function update(Request $request, string $role): RedirectResponse
    {
        $tenant = $this->tenant();
        $data = $request->validate(['permissions' => ['present', 'array'], 'permissions.*' => ['string', 'max:100']]);

        $diff = $this->roles->save($tenant, $role, $data['permissions'], $request->user()->id);
        if ($diff['added'] || $diff['removed']) {
            $this->audit->log('roles.updated', null, ['role' => $role, 'added' => $diff['added'], 'removed' => $diff['removed']]);
        }

        return back()->with('success', 'Permisos guardados. Rigen desde la próxima pantalla que abra cada persona.');
    }

    public function reset(Request $request, string $role): RedirectResponse
    {
        $tenant = $this->tenant();
        $this->roles->reset($tenant, $role, $request->user());
        $this->audit->log('roles.reset', null, ['role' => $role]);

        return back()->with('success', 'El rol volvió a los permisos de su rol base.');
    }

    private function tenant(): Tenant
    {
        // Se personaliza dentro de una empresa: en la vista global el Super Admin elige una antes
        $tenant = Tenant::find(current_tenant_id_or_null());
        abort_unless($tenant, 422, 'Elige una empresa para personalizar sus roles.');

        return $tenant;
    }
}
