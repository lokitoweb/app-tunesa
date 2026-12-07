<?php

namespace Tests\Feature;

use App\Modules\Core\Services\RolePermissions;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Notifications\RequisitionPending;
use App\Modules\Finance\Notifications\RequisitionReviewed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Requerimientos desde la app: el colaborador escribe la glosa y lo demás sale de su cuenta */
class RequisitionAppTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_a_collaborator_requests_with_only_the_detail_when_the_role_allows_it(): void
    {
        Notification::fake();
        $this->seedRoles();
        $tn = $this->makeTenant('turismo', ['company_name' => 'Turismo Negreiros']);
        $piura = $this->makeBranch($tn, ['name' => 'AG. PIURA', 'address' => 'TERRAPUERTO', 'document_series' => 'PIUR01']);
        $this->makeBranch($tn, ['name' => 'AG. TRUJILLO', 'address' => 'Prol. César Vallejo 1390', 'document_series' => 'TRUX01']);
        $ana = $this->makeUser($tn, 'employee', ['first_name' => 'Ana', 'last_name' => 'Ruiz', 'position' => 'COUNTER']);
        $ana->branches()->attach($piura->id, ['is_primary' => true]);
        $manager = $this->makeUser($tn, 'manager');
        $logistics = $this->makeUser($tn, 'logistics');
        $send = ['agency' => 'AG. PIURA', 'detail' => 'Dos sillas para el counter', 'delivery_place' => 'AG. TRUJILLO · Prol. César Vallejo 1390'];

        // El Colaborador no lo trae; la empresa lo activa en Roles y permisos
        $this->actingIn($ana, $tn)->getJson('/api/auth/me')->assertJsonPath('data.permissions.can_create_requisitions', false);
        $this->postJson('/api/requisitions', $send)->assertForbidden();
        $roles = app(RolePermissions::class);
        $roles->save($tn, 'employee', [...$roles->effective($tn)['employee'], 'requisitions.app'], null);
        app(TenantContext::class)->clear();
        $this->actingIn($ana, $tn)->getJson('/api/auth/me')->assertJsonPath('data.permissions.can_create_requisitions', true);

        // La app ya sabe quién es y de qué agencia; puede elegir otro lugar de entrega
        $this->getJson('/api/requisitions/options')->assertOk()->assertJsonPath('data.position', 'COUNTER')->assertJsonPath('data.company', 'Turismo Negreiros')
            ->assertJsonCount(1, 'data.agencies')->assertJsonPath('data.agencies.0.place', 'AG. PIURA · TERRAPUERTO')->assertJsonCount(2, 'data.places');
        $this->postJson('/api/requisitions', ['detail' => ''] + $send)->assertJsonValidationErrors('detail');
        $this->postJson('/api/requisitions', ['agency' => 'AG. TRUJILLO'] + $send)->assertJsonValidationErrors('agency');
        $code = 'RQ-TN-PIUR01-000001-' . now()->year;
        $this->postJson('/api/requisitions', $send)->assertCreated()->assertJsonPath('data.code', $code)->assertJsonPath('data.stage_label', 'Solicitado');
        // El mismo envío repetido (sin señal) no se duplica ni vuelve a avisar
        $this->postJson('/api/requisitions', $send)->assertCreated()->assertJsonPath('data.code', $code);
        $r = Requisition::withoutGlobalScopes()->sole();
        $this->assertSame([$ana->id, $ana->id, 'Ana Ruiz', 'COUNTER', $ana->email, 'TERRAPUERTO', $send['delivery_place'], null],
            [$r->user_id, $r->requester_id, $r->requested_by, $r->position, $r->email, $r->site, $r->delivery_place, $r->classification]);
        Notification::assertSentToTimes($manager, RequisitionPending::class, 1);
        Notification::assertSentTo($ana, RequisitionReviewed::class);

        // Solo ve los suyos
        $this->getJson('/api/requisitions')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.code', $code);
        app(TenantContext::class)->clear();
        $this->actingIn($this->makeUser($tn, 'employee'), $tn)->getJson('/api/requisitions')->assertOk()->assertJsonPath('meta.total', 0);
        $this->flushHeaders();

        // Gerencia aprueba en el panel; logística pone la clasificación junto con los productos
        app(TenantContext::class)->clear();
        $this->actingAs($manager)->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $items = ['items' => [['kind' => 'product', 'product' => 'SILLA', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 2]]];
        $this->actingAs($logistics)->put("/requisitions/{$r->id}/items", $items)->assertSessionHasErrors('classification');
        $this->put("/requisitions/{$r->id}/items", $items + ['classification' => 'SUMINISTROS'])->assertSessionHasNoErrors();
        $this->assertSame('SUMINISTROS', $r->fresh()->classification);
        $this->put("/requisitions/{$r->id}/items", $items + ['classification' => 'REPUESTOS'])->assertSessionHasNoErrors();
        $this->assertSame('SUMINISTROS', $r->fresh()->classification, 'la ya puesta no se cambia desde los productos');
    }
}
