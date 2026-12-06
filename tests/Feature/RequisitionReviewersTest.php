<?php

namespace Tests\Feature;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\TenantContext;
use App\Modules\Finance\Models\DocumentSequence;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Notifications\RequisitionPending;
use App\Modules\Finance\Notifications\RequisitionReviewed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Requerimiento por agencia, colaborador con su cargo, y quién valida en cada empresa */
class RequisitionReviewersTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tn;

    private Branch $trujillo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->tn = $this->makeTenant('turismo', ['company_name' => 'Turismo Negreiros']);
        $this->trujillo = $this->makeBranch($this->tn, ['name' => 'AG. TRUJILLO', 'document_series' => 'TRUX01']);
    }

    private function register(User $by, array $overrides = [])
    {
        app(TenantContext::class)->clear();

        return $this->actingAs($by)->post('/requisitions', $overrides + [
            'requested_at' => '2026-12-06', 'detail' => 'Faros', 'agency' => 'AG. TRUJILLO', 'requester_id' => $by->id, 'classification' => 'REPUESTOS',
            'priority' => 'NORMAL', 'items' => [['product' => 'Faro', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 1]],
        ]);
    }

    private function approve(User $by, Requisition $r)
    {
        app(TenantContext::class)->clear();

        return $this->actingAs($by)->post("/requisitions/{$r->id}/review", ['decision' => 'approved']);
    }

    public function test_the_number_uses_the_agency_series_without_repeating_the_company(): void
    {
        $y = now()->year;
        // Serie ya guardada con la abreviatura (datos actuales de producción): no se repite
        $this->makeBranch($this->tn, ['name' => 'AG. CHICLAYO', 'document_series' => 'TN-cxyo01']);
        $boss = $this->makeUser($this->tn, 'supervisor');

        $this->register($boss, ['agency' => ''])->assertSessionHasErrors('agency');
        $this->register($boss, ['agency' => 'OTRA'])->assertSessionHasErrors('agency');
        $this->register($boss)->assertSessionHasNoErrors();
        $this->register($boss, ['agency' => 'AG. CHICLAYO'])->assertSessionHasNoErrors();
        $this->register($boss, ['agency' => 'AG. CHICLAYO'])->assertSessionHasNoErrors();
        $this->assertSame(["RQ-TN-TRUX01-000001-{$y}", "RQ-TN-CXYO01-000001-{$y}", "RQ-TN-CXYO01-000002-{$y}"],
            Requisition::withoutGlobalScopes()->orderBy('id')->pluck('code')->all());

        // Con el número emitido la agencia ya no cambia
        $r = Requisition::withoutGlobalScopes()->orderBy('id')->first();
        $this->actingAs($boss)->put("/requisitions/{$r->id}", ['agency' => 'AG. CHICLAYO'])->assertSessionHasErrors('agency');

        // Al guardar la sede, la serie queda limpia y no choca con la de otra
        $branch = ['name' => 'AG. PIURA', 'address' => 'Piura', 'latitude' => -5.19, 'longitude' => -80.63, 'allowed_radius_meters' => 100];
        $admin = $this->makeUser($this->tn, 'company_admin');
        $this->actingAs($admin)->post('/branches', $branch + ['document_series' => 'tn-trux01'])->assertSessionHasErrors('document_series');
        $this->actingAs($admin)->post('/branches', $branch + ['document_series' => 'tn-piur01'])->assertSessionHasNoErrors();
        $this->assertSame('PIUR01', Branch::withoutGlobalScopes()->where('name', 'AG. PIURA')->value('document_series'));
        $this->assertSame('001', DocumentSequence::seriesFor(null, $this->tn));
    }

    public function test_the_collaborator_brings_position_and_is_notified_with_the_registrar(): void
    {
        Notification::fake();
        $boss = $this->makeUser($this->tn, 'supervisor');
        $manager = $this->makeUser($this->tn, 'manager');
        $ana = $this->makeUser($this->tn, 'employee', ['first_name' => 'Ana', 'last_name' => 'Ruiz', 'position' => 'COUNTER']);
        $ana->branches()->attach($this->trujillo->id, ['is_primary' => true]);
        $alien = $this->makeUser($this->makeTenant('other'), 'employee');

        $this->actingAs($boss)->get('/requisitions/create')->assertInertia(fn ($p) => $p->where('collaborators',
            fn ($c) => collect($c)->firstWhere('id', $ana->id)['agencies'] === ['AG. TRUJILLO'] && ! collect($c)->contains('id', $alien->id)));
        $this->register($boss, ['requester_id' => $alien->id])->assertSessionHasErrors('requester_id');
        $this->register($boss, ['requester_id' => $ana->id])->assertSessionHasNoErrors();

        $r = Requisition::withoutGlobalScopes()->sole();
        $this->assertSame(['Ana Ruiz', 'COUNTER', $ana->id, $boss->id], [$r->requested_by, $r->position, $r->requester_id, $r->user_id]);
        Notification::assertSentTo([$boss, $ana], RequisitionReviewed::class);
        Notification::assertSentTo($manager, RequisitionPending::class, fn ($n) => str_contains($n->body(), 'Ana Ruiz'));
        Notification::assertNotSentTo([$boss, $ana, $alien], RequisitionPending::class);

        // Sin acceso a Requerimientos, el correo no lleva un enlace que no podría abrir
        $this->assertNull((new RequisitionReviewed($r))->toMail($ana)->actionUrl);
        $this->assertNotNull((new RequisitionReviewed($r))->toMail($boss)->actionUrl);

        Notification::fake();
        $this->approve($manager, $r)->assertSessionHasNoErrors();
        Notification::assertSentTo([$boss, $ana], RequisitionReviewed::class, fn ($n) => $n->type() === 'requisition.approved');
    }

    public function test_nobody_approves_their_own_and_only_the_designated_person_validates(): void
    {
        $cyp = $this->makeTenant('cyp', ['company_name' => 'Group']);
        $admin = $this->makeUser($this->tn, 'company_admin');
        $robert = $this->makeUser($this->tn, 'manager');
        // Rocío es de Group C&P y valida en Turismo Negreiros
        $rocio = $this->makeUser($cyp, 'company_admin');
        $boss = $this->makeUser($this->tn, 'supervisor');

        // Nadie aprueba lo que registró ni lo que otro registró a su nombre
        $this->register($robert)->assertSessionHasNoErrors();
        $own = Requisition::withoutGlobalScopes()->sole();
        $this->approve($robert, $own)->assertForbidden();
        $this->approve($admin, $own)->assertSessionHasNoErrors();
        $this->register($boss, ['requester_id' => $robert->id])->assertSessionHasNoErrors();
        $this->approve($robert, Requisition::withoutGlobalScopes()->latest('id')->first())->assertForbidden();

        // Designar: sin acceso a la empresa no; con acceso sí; sin permiso para aprobar tampoco
        app(TenantContext::class)->clear();
        $designate = ['position' => 'Gerente', 'can_approve' => 1, 'is_active' => 1];
        $this->actingAs($admin)->post('/signatories', $designate + ['user_id' => $rocio->id])->assertSessionHasErrors('user_id');
        $this->actingAs($admin)->post('/signatories', $designate + ['user_id' => $boss->id])->assertSessionHasErrors('can_approve');
        $rocio->extraTenants()->attach($this->tn->id);
        $this->actingAs($admin)->post('/signatories', $designate + ['user_id' => $rocio->id])->assertSessionHasNoErrors();
        $this->actingAs($admin)->get('/signatories')->assertInertia(fn ($p) => $p->where('signatories.0.name', $rocio->full_name));

        // Con alguien designado, los demás con permiso ya no aprueban y el aviso le llega a ella
        Notification::fake();
        $this->register($boss)->assertSessionHasNoErrors();
        $r = Requisition::withoutGlobalScopes()->latest('id')->first();
        Notification::assertSentTo($rocio, RequisitionPending::class);
        Notification::assertNotSentTo([$admin, $robert], RequisitionPending::class);
        $this->approve($robert, $r)->assertForbidden();
        $this->approve($admin, $r)->assertForbidden();
        app(TenantContext::class)->clear();
        $this->actingAs($rocio->fresh())->post('/admin/switch-tenant', ['tenant_id' => $this->tn->id, 'next' => '/requisitions']);
        $this->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', $rocio->id], [$r->fresh()->stage, $r->fresh()->reviewed_by_id]);
        $this->flushSession();

        // Si la única designada es quien lo pide, valida otro con el permiso (no queda trabado)
        $r->forceFill(['stage' => 'requested', 'requester_id' => $rocio->id])->saveQuietly();
        $this->approve($robert, $r)->assertSessionHasNoErrors();
        $this->assertSame('approved', $r->fresh()->stage);
    }

    public function test_one_legal_representative_and_express_limit_are_managed_by_the_admin(): void
    {
        $admin = $this->makeUser($this->tn, 'company_admin');
        $boss = $this->makeUser($this->tn, 'supervisor');
        foreach ([$this->makeUser($this->tn, 'manager'), $this->makeUser($this->tn, 'manager')] as $person) {
            $this->actingAs($admin)->post('/signatories', ['user_id' => $person->id, 'position' => 'Gerente', 'is_legal_representative' => 1])->assertSessionHasNoErrors();
        }
        $this->assertSame([$person->id], Signatory::withoutGlobalScopes()->where('is_legal_representative', true)->pluck('user_id')->all());

        $this->actingAs($this->makeUser($this->tn, 'accountant'))->put('/signatories/express-limit', ['express_limit' => 5000])->assertForbidden();
        $this->actingAs($admin)->put('/signatories/express-limit', ['express_limit' => 300])->assertSessionHasNoErrors();
        $this->register($boss, ['is_express' => true, 'amount' => 300])->assertSessionHasErrors('amount');
        $this->register($boss, ['is_express' => true, 'amount' => 299])->assertSessionHasNoErrors();
        $this->assertSame(600, Requisition::expressLimit($this->makeTenant('other')), 'las demás empresas conservan el suyo');
    }
}
