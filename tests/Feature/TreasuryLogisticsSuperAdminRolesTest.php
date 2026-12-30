<?php

namespace Tests\Feature;

use App\Modules\Core\Models\Role;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\RolePermissions;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Notifications\RequisitionReviewed;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/**
 * Rol Tesorería (lo financiero que ya existe), Logística con acceso a varias empresas y el Super Admin que aprueba
 * o rechaza requerimientos en cualquier empresa como la persona designada.
 */
class TreasuryLogisticsSuperAdminRolesTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tn;

    private Tenant $cyp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->tn = $this->makeTenant('turismo', ['company_name' => 'Turismo Negreiros']);
        $this->cyp = $this->makeTenant('cyp', ['company_name' => 'Group C&P']);
        $this->makeBranch($this->tn, ['name' => 'AG. TRUJILLO', 'document_series' => 'TRUX01']);
        $this->makeBranch($this->cyp, ['name' => 'SEDE LIMA', 'document_series' => 'LIMA01']);
    }

    private function register(User $by, Tenant $in, array $overrides = []): Requisition
    {
        app(TenantContext::class)->clear();
        $this->actingAs($by);
        if ((int) $by->tenant_id !== $in->id) {
            $this->post('/admin/switch-tenant', ['tenant_id' => $in->id])->assertRedirect();
        }
        $this->post('/requisitions', $overrides + [
            'requested_at' => now()->toDateString(), 'detail' => 'Faros', 'agency' => $in->id === $this->tn->id ? 'AG. TRUJILLO' : 'SEDE LIMA',
            'requester_id' => $by->id, 'classification' => 'REPUESTOS', 'priority' => 'NORMAL',
            'items' => [['product' => 'Faro', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $this->flushSession();
        app(TenantContext::class)->clear();

        return Requisition::withoutGlobalScopes()->latest('id')->first();
    }

    /** Rocío (Group C&P) es la designada para validar en Turismo Negreiros */
    private function designateRocio(): User
    {
        $rocio = $this->makeUser($this->cyp, 'company_admin', ['first_name' => 'Rocío']);
        $rocio->extraTenants()->attach($this->tn->id);
        Signatory::withoutGlobalScopes()->create(['tenant_id' => $this->tn->id, 'user_id' => $rocio->id, 'position' => 'Gerente', 'can_approve' => true, 'is_active' => true]);

        return $rocio;
    }

    // ── Tesorería ──────────────────────────────────────────────────────────────────────────────

    public function test_treasury_role_is_a_system_role_with_the_finance_modules_and_nothing_to_approve(): void
    {
        $this->assertContains(Role::TREASURY, Role::ALL);
        $this->assertSame('Tesorería', Role::system()->where('slug', Role::TREASURY)->value('name'));

        $t = $this->makeUser($this->tn, Role::TREASURY);
        foreach (['treasury.view', 'treasury.pay', 'bank.reconcile', 'fixed_costs.manage', 'suppliers.view', 'requisitions.view_all', 'dashboard.view', 'attendance.mark'] as $p) {
            $this->assertTrue($t->hasPermission($p), "Tesorería debería tener {$p}");
        }
        // Quien paga no aprueba ni autoriza; no compra ni administra personas
        foreach (['requisitions.approve', 'petty_cash.authorize', 'purchasing.manage', 'suppliers.manage', 'users.manage', 'signatories.manage', 'roles.manage', 'tenants.manage', 'payroll.cut'] as $p) {
            $this->assertFalse($t->hasPermission($p), "Tesorería no debería tener {$p}");
        }

        // Cada pantalla financiera abre; las de otros roles no
        $this->actingAs($t);
        foreach (['/treasury', '/bank-reconciliation', '/cash-flow', '/finance-reports', '/fixed-costs', '/petty-cash', '/suppliers', '/requisitions', '/dashboard'] as $url) {
            $this->get($url)->assertOk();
        }
        foreach (['/signatories', '/settings/roles', '/products', '/employees/create'] as $url) {
            $this->assertContains($this->get($url)->status(), [403, 404], $url);
        }
        // Reportes de finanzas: los de Tesorería sí; el de colaboradores (users.manage) no
        $this->get('/finance-reports/scheduled?from=2026-01-01&to=2026-12-31')->assertOk();
        $this->get('/finance-reports/employees?from=2026-01-01&to=2026-12-31')->assertForbidden();
    }

    public function test_treasury_can_be_assigned_by_hr_customized_per_company_and_given_other_companies(): void
    {
        $hr = $this->makeUser($this->tn, 'hr_manager');
        $this->assertTrue($hr->canAssignRole(Role::TREASURY));
        $this->assertFalse($this->makeUser($this->tn, 'supervisor')->canAssignRole(Role::TREASURY));

        // Roles y permisos: la empresa lo ajusta como a los demás
        $roles = app(RolePermissions::class);
        $this->assertArrayHasKey(Role::TREASURY, $roles->standard());
        $t = $this->makeUser($this->tn, Role::TREASURY);
        $root = $this->makeUser(null, 'super_admin');
        $roles->save($this->tn, Role::TREASURY, array_values(array_diff($roles->effective($this->tn)[Role::TREASURY], ['bank.reconcile'])), $root->id);
        User::forgetPermissionMemo();
        $this->assertFalse($t->fresh()->hasPermission('bank.reconcile'));
        $this->assertTrue($t->fresh()->hasPermission('treasury.pay'));

        // Acceso a varias empresas: aparece y se le asigna
        $this->actingAs($root)->get('/settings/company-access')->assertOk()->assertSee($t->full_name);
        $this->put('/settings/company-access', ['people' => [$t->id], 'access' => [$t->id => [$this->cyp->id]]])->assertSessionHasNoErrors();
        $this->assertSame([$this->cyp->id], $t->fresh()->extraTenantIds());
        $this->flushSession();
        app(TenantContext::class)->clear();
        $this->actingAs($t->fresh())->post('/admin/switch-tenant', ['tenant_id' => $this->cyp->id])->assertRedirect();
        $this->get('/treasury')->assertOk();
        $this->assertSame($this->cyp->id, app(TenantContext::class)->id());
    }

    public function test_the_api_and_the_employee_form_accept_the_treasury_role(): void
    {
        $this->actingIn($this->makeUser($this->tn, 'hr_manager'), $this->tn)
            ->getJson('/api/admin/roles')->assertOk()
            ->assertJsonCount(count(Role::ALL) - 1, 'data.roles')
            ->assertJsonFragment(['slug' => Role::TREASURY, 'name' => 'Tesorería']);

        $this->assertSame('Tesorería', \App\Modules\Core\Support\Labels::options('user_role')[Role::TREASURY]);

        // RR. HH. lo da desde la ficha del colaborador (alta)
        $this->actingAs($this->makeUser($this->tn, 'hr_manager'))->get('/employees')->assertOk()->assertSee('Tesorería');
    }

    public function test_the_seeder_sync_creates_the_treasury_role_on_an_existing_database(): void
    {
        Role::whereNull('tenant_id')->where('slug', Role::TREASURY)->delete();
        $this->assertNull(Role::system()->where('slug', Role::TREASURY)->first());
        $this->assertTrue(\App\Modules\Core\Support\SystemRoles::sync());
        $this->assertEqualsCanonicalizing(
            RolesAndPermissionsSeeder::expand(RolesAndPermissionsSeeder::ROLES[Role::TREASURY][2]),
            Role::system()->where('slug', Role::TREASURY)->first()->permissions()->pluck('slug')->all(),
        );
        // Los demás roles quedan igual
        $this->assertTrue($this->makeUser($this->tn, 'logistics')->hasPermission('purchasing.manage'));
        $this->assertFalse($this->makeUser($this->tn, 'logistics')->hasPermission('treasury.pay'));
    }

    // ── Logística en varias empresas ─────────────────────────────────────────────────────────────

    public function test_logistics_with_access_to_another_company_works_there_with_its_role(): void
    {
        $root = $this->makeUser(null, 'super_admin');
        $lucia = $this->makeUser($this->tn, 'logistics', ['first_name' => 'Lucía', 'last_name' => 'Logística']);
        Supplier::withoutGlobalScopes()->create(['tenant_id' => $this->cyp->id, 'ruc' => '20999999991', 'name' => 'PROVEEDOR CYP SAC', 'is_active' => true]);
        Supplier::withoutGlobalScopes()->create(['tenant_id' => $this->tn->id, 'ruc' => '20999999992', 'name' => 'PROVEEDOR TN SAC', 'is_active' => true]);

        // Sin acceso asignado no entra a la otra empresa
        $this->actingAs($lucia)->post('/admin/switch-tenant', ['tenant_id' => $this->cyp->id])->assertForbidden();
        $this->flushSession();

        // El Super Admin le da Group C&P en Acceso a varias empresas
        app(TenantContext::class)->clear();
        $this->actingAs($root)->get('/settings/company-access')->assertOk()->assertSee('Lucía Logística');
        $this->put('/settings/company-access', ['people' => [$lucia->id], 'access' => [$lucia->id => [$this->cyp->id]]])->assertSessionHasNoErrors();
        $this->flushSession();

        // Cambia a Group C&P: ve sus proveedores (no los de su empresa) y registra ahí
        app(TenantContext::class)->clear();
        $this->actingAs($lucia->fresh())->post('/admin/switch-tenant', ['tenant_id' => $this->cyp->id])->assertRedirect();
        $this->get('/suppliers')->assertOk()->assertInertia(fn ($p) => $p->where('suppliers.data', fn ($s) => collect($s)->pluck('name')->all() === ['PROVEEDOR CYP SAC']));
        $this->get('/requisitions')->assertOk();
        $this->get('/products')->assertOk();
        $this->get('/inventory')->assertOk();
        $this->post('/requisitions', [
            'requested_at' => now()->toDateString(), 'detail' => 'Llantas', 'agency' => 'SEDE LIMA', 'requester_id' => $lucia->id,
            'classification' => 'REPUESTOS', 'priority' => 'NORMAL', 'items' => [['product' => 'Llanta', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $r = Requisition::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame([$this->cyp->id, $lucia->id], [(int) $r->tenant_id, $r->user_id]);

        // Rigen los permisos de Logística: no aprueba requerimientos ni ve Tesorería
        $this->get('/treasury')->assertForbidden();
        $this->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertForbidden();
    }

    public function test_company_access_lists_anyone_with_the_panel_and_assigns_person_by_person(): void
    {
        $illari = $this->makeTenant('illari', ['company_name' => 'Illari']);
        $this->makeBranch($illari, ['name' => 'SEDE ILLARI', 'document_series' => 'ILLA01']);
        $tunesa = $this->makeTenant('tunesa', ['company_name' => 'Tunesa Express']);
        $root = $this->makeUser(null, 'super_admin');

        // Turismo: "Operador logístico" es un rol propio basado en Colaborador, con panel y requerimientos
        $roles = app(RolePermissions::class);
        $operator = $roles->createCustom($this->tn, 'Operador logístico', 'employee', null);
        $roles->save($this->tn, $operator->slug, [...$roles->effective($this->tn)[$operator->slug],
            'dashboard.view', 'suppliers.view', 'requisitions.create', 'requisitions.view_all', 'purchasing.manage'], $root->id);
        $pedro = $this->makeUser($this->tn, 'employee', ['first_name' => 'Pedro', 'last_name' => 'Operador', 'custom_role_id' => $operator->id]);
        // Tunesa Express: Alice, operadora logística (rol Logística), se queda solo en su empresa
        $alice = $this->makeUser($tunesa, 'logistics', ['first_name' => 'Alice', 'last_name' => 'Logística']);
        // El de finanzas que paga en todas: Tesorería
        $pago = $this->makeUser($this->tn, 'treasury', ['first_name' => 'Pablo', 'last_name' => 'Finanzas']);
        // Ni un colaborador sin panel ni RR. HH./Supervisor cambian
        $this->makeUser($this->tn, 'employee', ['first_name' => 'Cajero', 'last_name' => 'Sinpanel']);
        $hr = $this->makeUser($this->tn, 'hr_manager', ['first_name' => 'Rosa', 'last_name' => 'RRHH']);
        $sup = $this->makeUser($this->tn, 'supervisor', ['first_name' => 'Juan', 'last_name' => 'Supervisor']);
        User::forgetPermissionMemo();

        app(TenantContext::class)->clear();
        $this->actingAs($root)->get('/settings/company-access')->assertOk()
            ->assertSee('Pedro Operador')->assertSee('Operador logístico')->assertSee('Alice Logística')->assertSee('Pablo Finanzas')
            ->assertSee('Rosa RRHH')->assertSee('Juan Supervisor')->assertDontSee('Cajero Sinpanel');

        $others = [$this->cyp->id, $illari->id];
        $this->put('/settings/company-access', [
            'people' => [$pedro->id, $alice->id, $pago->id, $hr->id, $sup->id],
            'access' => [$pedro->id => $others, $pago->id => [...$others, $tunesa->id], $hr->id => $others, $sup->id => [$this->cyp->id]],
        ])->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing($others, $pedro->fresh()->extraTenantIds());
        $this->assertEqualsCanonicalizing([...$others, $tunesa->id], $pago->fresh()->extraTenantIds());
        $this->assertEqualsCanonicalizing($others, $hr->fresh()->extraTenantIds());
        $this->assertSame([$this->cyp->id], $sup->fresh()->extraTenantIds());
        $this->assertSame([], $alice->fresh()->extraTenantIds());
        $this->flushSession();

        // Pedro cambia a Illari y trabaja ahí con su rol propio: registra un requerimiento y cotiza
        app(TenantContext::class)->clear();
        $this->actingAs($pedro->fresh())->post('/admin/switch-tenant', ['tenant_id' => $illari->id])->assertRedirect();
        $this->get('/requisitions')->assertOk();
        $this->get('/products')->assertOk();
        $this->post('/requisitions', [
            'requested_at' => now()->toDateString(), 'detail' => 'Llantas Illari', 'agency' => 'SEDE ILLARI', 'requester_id' => $pedro->id,
            'classification' => 'REPUESTOS', 'priority' => 'NORMAL', 'items' => [['product' => 'Llanta', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $this->assertSame($illari->id, (int) Requisition::withoutGlobalScopes()->latest('id')->value('tenant_id'));
        // Pero sigue sin lo que su rol no tiene
        $this->get('/treasury')->assertForbidden();
        // Y a Tunesa Express no entra (no se la asignaron)
        $this->post('/admin/switch-tenant', ['tenant_id' => $tunesa->id])->assertForbidden();
        $this->flushSession();

        // Su rol propio no rige en una empresa que no le asignaron
        $this->assertFalse($pedro->fresh()->permissionSlugs($tunesa->id) === $pedro->fresh()->permissionSlugs($illari->id));
        $this->assertNotContains('requisitions.create', $pedro->fresh()->permissionSlugs($tunesa->id));

        // Alice sigue solo en Tunesa Express
        app(TenantContext::class)->clear();
        $this->actingAs($alice->fresh())->post('/admin/switch-tenant', ['tenant_id' => $this->tn->id])->assertForbidden();
        $this->flushSession();

        // El de finanzas paga en todas
        foreach ([$this->cyp, $illari, $tunesa] as $company) {
            app(TenantContext::class)->clear();
            $this->actingAs($pago->fresh())->post('/admin/switch-tenant', ['tenant_id' => $company->id])->assertRedirect();
            $this->get('/treasury')->assertOk();
            $this->assertSame($company->id, app(TenantContext::class)->id());
            $this->flushSession();
        }
    }

    // ── Super Admin aprueba como la persona designada ────────────────────────────────────────────

    public function test_super_admin_approves_and_rejects_in_any_company_even_with_a_designated_reviewer(): void
    {
        Notification::fake();
        $rocio = $this->designateRocio();
        $boss = $this->makeUser($this->tn, 'supervisor');
        $manager = $this->makeUser($this->tn, 'manager');
        $root = $this->makeUser(null, 'super_admin', ['first_name' => 'Jorge']);
        $cypBoss = $this->makeUser($this->cyp, 'supervisor');

        // Con la empresa elegida
        $r = $this->register($boss, $this->tn);
        $this->actingAs($manager)->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertForbidden();
        app(TenantContext::class)->clear();
        $this->actingAs($root)->post('/admin/switch-tenant', ['tenant_id' => $this->tn->id])->assertRedirect();
        $this->get("/requisitions/{$r->id}")->assertOk()->assertInertia(fn ($p) => $p->where('can.approve', true));
        $this->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', $root->id], [$r->fresh()->stage, $r->fresh()->reviewed_by_id]);
        Notification::assertSentTo($boss, RequisitionReviewed::class, fn ($n) => $n->type() === 'requisition.approved');
        $this->flushSession();

        // En la vista global (todas las empresas): aprueba y rechaza sin que le pregunten la empresa
        foreach ([$this->tn, $this->cyp] as $company) {
            $requester = $company->is($this->tn) ? $boss : $cypBoss;
            $ok = $this->register($requester, $company);
            $no = $this->register($requester, $company);
            app(TenantContext::class)->clear();
            $this->actingAs($root)->get("/requisitions/{$ok->id}")->assertOk()->assertInertia(fn ($p) => $p->where('can.approve', true));
            $this->post("/requisitions/{$ok->id}/review", ['decision' => 'approved'])->assertRedirect()->assertSessionHasNoErrors();
            $this->post("/requisitions/{$no->id}/review", ['decision' => 'rejected'])->assertSessionHasErrors('notes');
            $this->post("/requisitions/{$no->id}/review", ['decision' => 'rejected', 'notes' => 'Sin presupuesto'])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame(['approved', $root->id], [$ok->fresh()->stage, $ok->fresh()->reviewed_by_id]);
            $this->assertSame(['rejected', 'Sin presupuesto'], [$no->fresh()->stage, $no->fresh()->notes]);
            // Corrige un rechazo por error, como la designada
            $this->post("/requisitions/{$no->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
            $this->assertSame('approved', $no->fresh()->stage);
            // Ya revisado: no se revisa dos veces
            $this->post("/requisitions/{$ok->id}/review", ['decision' => 'rejected', 'notes' => 'x'])->assertStatus(422);
            // Sigue en la vista global
            $this->assertNull(session('admin_tenant_id'));
        }

        // La designada sigue aprobando como siempre
        $r2 = $this->register($boss, $this->tn);
        app(TenantContext::class)->clear();
        $this->actingAs($rocio->fresh())->post('/admin/switch-tenant', ['tenant_id' => $this->tn->id]);
        $this->post("/requisitions/{$r2->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame([$rocio->id], [$r2->fresh()->reviewed_by_id]);
    }

    public function test_super_admin_review_in_global_view_is_recorded_in_the_requisitions_company(): void
    {
        $boss = $this->makeUser($this->cyp, 'supervisor');
        $root = $this->makeUser(null, 'super_admin');
        $r = $this->register($boss, $this->cyp);

        app(TenantContext::class)->clear();
        $this->actingAs($root)->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $log = \App\Modules\Core\Models\AuditLog::withoutGlobalScopes()->where('action', 'requisition.approved')->sole();
        $this->assertSame([$this->cyp->id, $root->id], [(int) $log->tenant_id, (int) $log->user_id]);
        // Un requerimiento que no existe sigue sin existir
        app(TenantContext::class)->clear();
        $this->post('/requisitions/999999/review', ['decision' => 'approved'])->assertNotFound();
    }

    public function test_super_admin_can_approve_what_he_registered_or_requested_but_nobody_else_can(): void
    {
        $this->designateRocio();
        $root = $this->makeUser(null, 'super_admin');
        $boss = $this->makeUser($this->tn, 'supervisor');
        $emp = $this->makeUser($this->tn, 'employee');

        // Lo registra el Super Admin (con la empresa elegida) a nombre de un colaborador y lo aprueba él mismo
        app(TenantContext::class)->clear();
        $this->actingAs($root)->post('/admin/switch-tenant', ['tenant_id' => $this->tn->id])->assertRedirect();
        $this->post('/requisitions', [
            'requested_at' => now()->toDateString(), 'detail' => 'Prueba del flujo', 'agency' => 'AG. TRUJILLO', 'requester_id' => $emp->id,
            'classification' => 'REPUESTOS', 'priority' => 'NORMAL', 'items' => [['product' => 'Faro', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 1]],
        ])->assertSessionHasNoErrors();
        $mine = Requisition::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame($root->id, $mine->user_id);
        $this->get("/requisitions/{$mine->id}")->assertInertia(fn ($p) => $p->where('can.approve', true));
        $this->post("/requisitions/{$mine->id}/review", ['decision' => 'rejected', 'notes' => 'Prueba'])->assertSessionHasNoErrors();
        $this->post("/requisitions/{$mine->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', $root->id], [$mine->fresh()->stage, $mine->fresh()->reviewed_by_id]);
        $this->flushSession();

        // Uno pedido a su nombre, desde la vista global
        $asked = $this->register($boss, $this->tn);
        $asked->forceFill(['requester_id' => $root->id])->saveQuietly();
        app(TenantContext::class)->clear();
        $this->actingAs($root)->post("/requisitions/{$asked->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $asked->fresh()->stage);

        // Los demás roles siguen sin aprobar lo suyo: Gerencia, la administradora designada y la jefatura en el Express
        $manager = $this->makeUser($this->tn, 'manager');
        $own = $this->register($manager, $this->tn);
        app(TenantContext::class)->clear();
        $this->actingAs($manager)->get("/requisitions/{$own->id}")->assertInertia(fn ($p) => $p->where('can.approve', false));
        $this->post("/requisitions/{$own->id}/review", ['decision' => 'approved'])->assertForbidden();
        $admin = $this->makeUser($this->tn, 'company_admin');
        $ownAdmin = $this->register($admin, $this->tn);
        $ownAdmin->forceFill(['is_express' => true])->saveQuietly();
        app(TenantContext::class)->clear();
        $this->actingAs($admin)->post("/requisitions/{$ownAdmin->id}/review", ['decision' => 'approved'])->assertForbidden();
        $this->assertSame(['requested', 'requested'], [$own->fresh()->stage, $ownAdmin->fresh()->stage]);
    }

    public function test_super_admin_sees_the_pending_count_in_the_menu_in_the_global_view(): void
    {
        $this->designateRocio();
        $this->register($this->makeUser($this->tn, 'supervisor'), $this->tn);
        $this->register($this->makeUser($this->cyp, 'supervisor'), $this->cyp);
        $root = $this->makeUser(null, 'super_admin');
        $badge = fn () => collect(\App\Modules\Core\Support\PanelNavigation::for($root, request()))->pluck('items')->flatten(1)
            ->firstWhere('label', 'Requerimientos y compras')['badge'] ?? null;

        app(TenantContext::class)->clear();
        $this->assertSame(2, $badge());
        app(TenantContext::class)->set($this->tn);
        $this->assertSame(1, $badge());

        // En la vista global cada fila dice su empresa
        app(TenantContext::class)->clear();
        $this->actingAs($root)->get('/requisitions')->assertOk()
            ->assertInertia(fn ($p) => $p->where('requisitions.data', fn ($rows) => collect($rows)->pluck('company')->sort()->values()->all() === ['Group C&P', 'Turismo Negreiros']));
        // Con una empresa elegida no hace falta
        $this->post('/admin/switch-tenant', ['tenant_id' => $this->tn->id]);
        $this->get('/requisitions')->assertInertia(fn ($p) => $p->where('requisitions.data.0.company', null));
    }
}
