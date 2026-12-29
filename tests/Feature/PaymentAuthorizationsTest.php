<?php

namespace Tests\Feature;

use App\Modules\Core\Models\User;
use App\Modules\Finance\Models\PaymentInstallment;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Signatory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Autorizar pagos de todas las empresas (web y app) y permisos por persona sin cambiar el rol */
class PaymentAuthorizationsTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private function scheduled($tenant, float $amount = 100): PaymentInstallment
    {
        $r = Requisition::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'series' => 'RQ', 'number' => 1, 'requested_at' => now(), 'detail' => 'Llantas',
            'stage' => 'ordered', 'amount' => $amount, 'currency' => 'PEN', 'installments' => 1, 'purchase_order_number' => 'OC-000001']);

        return PaymentInstallment::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'requisition_id' => $r->id, 'installment' => 1, 'amount' => $amount,
            'status' => 'pending', 'due_date' => now()->toDateString(), 'scheduled_for' => now()->toDateString()]);
    }

    private function designate($tenant, User $user): void
    {
        Signatory::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'position' => 'Administrador', 'can_authorize' => true]);
    }

    public function test_designated_person_authorizes_every_company_from_web_and_app(): void
    {
        $this->seedRoles();
        [$home, $other, $foreign] = [$this->makeTenant('home'), $this->makeTenant('other'), $this->makeTenant('foreign')];
        $rocio = $this->makeUser($home, 'supervisor');
        $rocio->extraTenants()->attach($other->id);
        foreach ([$home, $other, $foreign] as $t) {
            $this->designate($t, $rocio); // en foreign está designada pero ya no tiene acceso
        }
        [$a, $b, $c] = [$this->scheduled($home), $this->scheduled($other), $this->scheduled($foreign)];

        // App: ve las dos empresas, con el nombre en el detalle, y autoriza la que no es la suya
        $this->actingIn($rocio, $home)->getJson('/api/auth/me')->assertOk()->assertJsonFragment(['can_authorize_payments' => true]);
        $list = $this->actingIn($rocio, $home)->getJson('/api/treasury/authorizations')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$a->id, $b->id], array_column($list, 'id'));
        $this->assertStringContainsString('Other', collect($list)->firstWhere('id', $b->id)['detail']);
        $this->actingIn($rocio, $home)->postJson("/api/treasury/authorizations/{$b->id}/authorize")->assertOk();
        $this->actingIn($rocio, $home)->postJson("/api/treasury/authorizations/{$c->id}/authorize")->assertNotFound();
        $this->assertSame($rocio->id, (int) $b->fresh()->authorized_by_id);

        // Web: sin permiso de Tesorería (es supervisora) entra a Autorizar pagos
        $this->app['auth']->forgetGuards();
        app(\App\Modules\Core\Services\TenantContext::class)->clear();
        $this->flushHeaders();
        $this->actingAs($rocio)->get('/payment-authorizations')->assertOk()->assertInertia(fn ($p) => $p->has('payments', 1)->where('payments.0.id', $a->id));
        // Todas o ninguna
        $this->post('/payment-authorizations', ['ids' => [$a->id, $c->id]])->assertNotFound();
        $this->assertNull($a->fresh()->authorized_at);
        $this->post('/payment-authorizations', ['ids' => [$a->id]])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($a->fresh()->authorized_at);
        $this->actingAs($this->makeUser($home, 'manager'))->get('/payment-authorizations')->assertForbidden();
    }

    public function test_super_admin_authorizes_all_companies_from_the_global_view(): void
    {
        $this->seedRoles();
        [$x, $y] = [$this->scheduled($this->makeTenant('uno')), $this->scheduled($this->makeTenant('dos'))];
        $super = $this->makeUser(null, 'super_admin');

        $this->actingAs($super)->get('/payment-authorizations')->assertOk()->assertInertia(fn ($p) => $p->has('payments', 2));
        $this->post('/payment-authorizations', ['ids' => [$x->id, $y->id]])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([$super->id, $super->id], [(int) $x->fresh()->authorized_by_id, (int) $y->fresh()->authorized_by_id]);
    }

    public function test_a_person_gets_one_permission_in_one_company_without_changing_role(): void
    {
        $this->seedRoles();
        [$acme, $other] = [$this->makeTenant('acme'), $this->makeTenant('other')];
        $admin = $this->makeUser($acme, 'company_admin');
        [$chosen, $peer] = [$this->makeUser($acme, 'supervisor'), $this->makeUser($acme, 'supervisor')];
        $chosen->extraTenants()->attach($other->id);
        $stranger = $this->makeUser($other, 'supervisor');
        $can = fn (User $u, string $p, ?int $t = null) => in_array($p, User::withoutGlobalScopes()->find($u->id)->permissionSlugs($t ?? $acme->id), true);

        $this->actingAs($admin)->put("/settings/roles/people/{$chosen->id}", ['permissions' => ['requisitions.approve', 'roles.manage', 'attendance.mark', 'employees.delete']])->assertSessionHasNoErrors();
        $this->assertTrue($can($chosen, 'requisitions.approve'));
        $this->assertFalse($can($peer, 'requisitions.approve'), 'solo esa persona');
        $this->assertFalse($can($chosen, 'requisitions.approve', $other->id), 'solo en esa empresa');
        $this->assertFalse($can($chosen, 'roles.manage'), 'los reservados no se otorgan');
        $this->assertFalse($can($chosen, 'employees.delete'));
        $this->assertSame('supervisor', $chosen->fresh()->role);
        $this->get('/settings/roles')->assertInertia(fn ($p) => $p->where('people', fn ($rows) => collect($rows)->firstWhere('id', $chosen->id)['extra'] === ['requisitions.approve']));

        $this->put("/settings/roles/people/{$chosen->id}", ['permissions' => []])->assertSessionHasNoErrors();
        $this->assertFalse($can($chosen, 'requisitions.approve'));
        // Ni otra empresa ni quien no administra roles
        $this->put("/settings/roles/people/{$stranger->id}", ['permissions' => []])->assertNotFound();
        $this->actingAs($peer)->put("/settings/roles/people/{$peer->id}", ['permissions' => ['requisitions.approve']])->assertForbidden();
    }
}
