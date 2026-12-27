<?php

namespace Tests\Feature;

use App\Modules\Core\Services\TenantContext;
use App\Modules\Finance\Models\Product;
use App\Modules\Finance\Models\QuoteRequest;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Notifications\SupplierDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Solicitud de cotización a proveedores (sisgere CREAR_SOLCOTIZACION / CRsolcoti) */
class QuoteRequestTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_one_sc_per_supplier_emailed_with_pdf(): void
    {
        Notification::fake();
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $a = Supplier::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'Con correo', 'ruc' => '20444444444', 'email' => 'ventas@prov.test', 'category' => 'FILTROS DE MANTENIMIENTO']);
        $b = Supplier::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'Sin correo', 'ruc' => '20555555555']);
        $requester = $this->makeUser($acme, 'supervisor');
        $logistics = $this->makeUser($acme, 'logistics');
        $manager = $this->makeUser($acme, 'manager');

        $this->actingAs($requester)->post('/requisitions', ['requested_at' => now()->toDateString(), 'area' => 'Flota', 'requested_by' => 'Ana', 'detail' => 'Filtros',
            'classification' => 'REPUESTOS', 'priority' => 'ALTO', 'items' => [['product' => 'Filtro', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 6]]]);
        $r = Requisition::withoutGlobalScopes()->sole();
        $payload = ['supplier_ids' => [$a->id, $b->id], 'delivery_mode' => 'delivery', 'delivery_place' => 'Taller Trujillo', 'quote_payment_terms' => 'Crédito 30 días'];

        // Sin aprobar no se solicita; quien pide no puede
        $this->actingAs($logistics)->post("/requisitions/{$r->id}/quote-requests", $payload)->assertStatus(422);
        $this->actingAs($manager)->post("/requisitions/{$r->id}/review", ['decision' => 'approved']);
        $this->actingAs($requester)->post("/requisitions/{$r->id}/quote-requests", $payload)->assertForbidden();
        // El rubro llega a la pantalla para filtrar los proveedores (sisgere MOSTRAR_proveedor_rubro)
        $this->actingAs($logistics)->get("/requisitions/{$r->id}")
            ->assertInertia(fn ($page) => $page->where('suppliers.0.category', 'FILTROS DE MANTENIMIENTO'));
        $this->actingAs($logistics)->post("/requisitions/{$r->id}/quote-requests", ['delivery_place' => ''] + $payload)->assertSessionHasErrors('delivery_place');

        $this->post("/requisitions/{$r->id}/quote-requests", $payload)->assertRedirect()->assertSessionHasNoErrors();
        $codes = QuoteRequest::withoutGlobalScopes()->orderBy('id')->pluck('code')->all();
        $this->assertCount(2, $codes);
        $this->assertStringStartsWith('SC-', $codes[0]);
        $this->assertNotSame($codes[0], $codes[1]);
        Notification::assertSentOnDemand(SupplierDocument::class, fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === 'ventas@prov.test'
            && str_starts_with((string) $n->attachment, '%PDF') && $n->attachmentName === "{$codes[0]}.pdf");
        Notification::assertSentOnDemandTimes(SupplierDocument::class, 1); // el proveedor sin correo no recibe nada
        $this->assertSame(['delivery', 'Taller Trujillo', 'Crédito 30 días'], [$r->fresh()->delivery_mode, $r->fresh()->delivery_place, $r->fresh()->quote_payment_terms]);

        // Reenviar conserva el SC de cada proveedor
        $this->post("/requisitions/{$r->id}/quote-requests", $payload)->assertSessionHasNoErrors();
        $this->assertSame($codes, QuoteRequest::withoutGlobalScopes()->orderBy('id')->pluck('code')->all());

        $qr = QuoteRequest::withoutGlobalScopes()->first();
        $this->get("/requisitions/{$r->id}/quote-requests/{$qr->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/requisitions/{$r->id}")->assertInertia(fn ($p) => $p->where('requisition.quote_requests.0.code', $codes[0]));
    }

    public function test_logistics_details_items_and_each_sc_keeps_what_was_sent(): void
    {
        Notification::fake();
        Storage::fake('private');
        $this->seedRoles();
        $acme = $this->makeTenant('acme');
        $branch = $this->makeBranch($acme, ['name' => 'AG. PIURA', 'address' => 'TERRAPUERTO', 'document_series' => 'PIUR01']);
        [$a, $b] = collect(['20444444444', '20555555555'])->map(fn ($ruc) => Supplier::withoutGlobalScopes()->create([
            'tenant_id' => $acme->id, 'name' => "Prov {$ruc}", 'ruc' => $ruc, 'address' => 'Av. Uno 1', 'phone' => '044111']))->all();
        $requester = $this->makeUser($acme, 'supervisor');
        $logistics = $this->makeUser($acme, 'logistics', ['position' => 'Jefe de logística']);
        $manager = $this->makeUser($acme, 'manager');
        $alien = $this->makeUser($this->makeTenant('other'), 'logistics');
        Signatory::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'user_id' => $manager->id, 'position' => 'Gerente', 'is_legal_representative' => true, 'is_active' => true]);

        // Solo la glosa; sin productos no se solicita ni se cotiza
        $this->actingAs($requester)->post('/requisitions', ['agency' => 'AG. PIURA', 'requested_at' => now()->toDateString(), 'requester_id' => $requester->id, 'detail' => 'Llantas del bus',
            'classification' => 'REPUESTOS', 'priority' => 'ALTO'])->assertSessionHasNoErrors();
        $r = Requisition::withoutGlobalScopes()->sole();
        $items = ['items' => [
            ['kind' => 'product', 'product' => 'LLANTA GOODYEAR', 'detail' => 'ARO 15', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 4, 'justification' => 'ABC-123'],
            ['kind' => 'product', 'product' => 'LLANTA GOODYEAR', 'detail' => 'ARO 18', 'unit' => 'UNIDAD (BIENES)', 'quantity' => 2],
            ['kind' => 'service', 'product' => 'MANO DE OBRA', 'detail' => 'Cambio de llantas', 'unit' => 'UNIDAD (SERVICIOS)', 'quantity' => 1],
        ]];
        $this->actingAs($logistics)->put("/requisitions/{$r->id}/items", $items)->assertStatus(422);
        $this->actingAs($manager)->post("/requisitions/{$r->id}/review", ['decision' => 'approved'])->assertSessionHasNoErrors();
        $place = 'AG. PIURA · TERRAPUERTO';
        $send = ['supplier_ids' => [$a->id], 'delivery_mode' => 'delivery', 'delivery_place' => $place];
        $this->actingAs($logistics)->post("/requisitions/{$r->id}/quote-requests", $send)->assertSessionHasErrors('supplier_ids');
        $this->actingAs($requester)->put("/requisitions/{$r->id}/items", $items)->assertForbidden();
        app(TenantContext::class)->clear();
        $this->actingAs($alien)->put("/requisitions/{$r->id}/items", $items)->assertNotFound();
        app(TenantContext::class)->clear();

        // Cada medida es un producto con su propio stock; volver a guardar no lo duplica
        $this->actingAs($logistics)->put("/requisitions/{$r->id}/items", $items)->assertSessionHasNoErrors();
        $this->put("/requisitions/{$r->id}/items", $items)->assertSessionHasNoErrors();
        $this->assertSame(['LLANTA GOODYEAR ARO 15', 'LLANTA GOODYEAR ARO 18', 'MANO DE OBRA'], Product::withoutGlobalScopes()->orderBy('name')->pluck('name')->all());
        $this->get("/requisitions/{$r->id}")->assertInertia(fn ($p) => $p->where('can.items', true)->where('addresses.0.place', $place)
            ->where('requisition.items.0.product', 'LLANTA GOODYEAR')->where('requisition.items.0.detail', 'ARO 15')->where('requisition.items.2.kind', 'service'));

        // Vista global del Super Admin: solo agencias, proveedores y productos de la empresa del requerimiento
        app(TenantContext::class)->clear();
        $other = $this->makeTenant('third');
        $this->makeBranch($other, ['name' => 'AG. AJENA', 'address' => 'Lejos 1']);
        Supplier::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'name' => 'Ajeno', 'ruc' => '20666666666']);
        Product::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'name' => 'Ajeno']);
        app(TenantContext::class)->clear();
        $this->actingAs($this->makeUser(null, 'super_admin'))->get("/requisitions/{$r->id}")
            ->assertInertia(fn ($p) => $p->has('addresses', 1)->has('suppliers', 2)->has('products', 3));
        app(TenantContext::class)->clear();
        $this->actingAs($logistics);

        // Cada solicitud guarda lo que se envió: otra condición para B no cambia la de A
        $this->post("/requisitions/{$r->id}/quote-requests", $send)->assertSessionHasNoErrors();
        $this->post("/requisitions/{$r->id}/quote-requests", ['supplier_ids' => [$b->id], 'delivery_mode' => 'pickup', 'quote_payment_terms' => 'Contado'])->assertSessionHasNoErrors();
        [$qa, $qb] = QuoteRequest::withoutGlobalScopes()->orderBy('id')->get()->all();
        $this->assertSame([$place, null, 'Av. Uno 1'], [$qa->snapshot['delivery_place'], $qa->snapshot['payment_terms'], $qa->snapshot['supplier']['address']]);
        $this->assertSame([null, 'Contado'], [$qb->snapshot['delivery_place'], $qb->snapshot['payment_terms']]);
        $this->assertSame([$logistics->full_name, $manager->full_name], [$qa->snapshot['prepared_by']['name'], $qa->snapshot['authorized_by']['name']]);
        $this->assertSame($place, $r->fresh()->delivery_place);

        // Formato de sisgere: datos del proveedor, entrega marcada y solo la firma del representante legal (la de quien elabora no sale)
        $this->get("/requisitions/{$r->id}/quote-requests/{$qa->id}/pdf")->assertOk();
        $sign = fn () => UploadedFile::fake()->image('firma.png', 100, 40)->store("finance/{$acme->id}/signatures", 'private');
        Signatory::withoutGlobalScopes()->where('user_id', $manager->id)->update(['signature_path' => $sign()]);
        Signatory::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'user_id' => $logistics->id, 'position' => 'Logística', 'is_active' => true, 'signature_path' => $sign()]);
        $html = '';
        View::composer('finance.quote-request', function ($view) use (&$html) {
            $html = json_encode([$view->getData()['s']['supplier'], $view->getData()['signs']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        });
        $this->get("/requisitions/{$r->id}/quote-requests/{$qa->id}/pdf")->assertOk();
        $this->assertStringContainsString('044111', $html);
        $this->assertSame(1, substr_count($html, 'data:image/png;base64,'));
        $this->assertStringContainsString('"Elaborado por":["' . $logistics->full_name . '",null]', $html);
        // La firma de logística no la convierte en aprobadora
        $this->get("/requisitions/{$r->id}")->assertInertia(fn ($p) => $p->where('requisition.approvers', [$manager->full_name . ' · Gerente']));

        // Copia firmada: privada, y esa solicitud ya no se vuelve a emitir
        $url = "/requisitions/{$r->id}/quote-requests/{$qa->id}/signed";
        $this->post($url, ['file' => UploadedFile::fake()->create('x.txt', 1, 'text/plain')])->assertSessionHasErrors('file');
        $this->post($url, ['file' => $this->fakePdf('firmada.pdf')])->assertSessionHasNoErrors();
        $this->get($url)->assertOk();
        $this->post("/requisitions/{$r->id}/quote-requests", $send)->assertSessionHasErrors('supplier_ids');
        app(TenantContext::class)->clear();
        $this->actingAs($alien)->get($url)->assertNotFound();
        app(TenantContext::class)->clear();

        // Con una cotización registrada los productos quedan fijos; al almacén solo entran los productos
        $this->actingAs($logistics)->post("/requisitions/{$r->id}/quotations", $this->pricedItems($r, 900) + ['supplier_id' => $a->id, 'currency' => 'PEN', 'file' => $this->fakePdf('c.pdf')])->assertSessionHasNoErrors();
        $this->put("/requisitions/{$r->id}/items", $items)->assertStatus(422);
        $order = ['quotation_id' => $r->quotations()->sole()->id, 'type' => 'purchase', 'payment_terms' => 'CREDITO', 'payment_method' => 'TRANSFERENCIA', 'payment_origin' => 'TRANSFERENCIA',
            'priority' => 'ALTO', 'installments' => 1, 'first_due_date' => now()->toDateString(), 'interval_days' => 30];
        $r->items()->update(['kind' => 'service']);
        $this->post("/requisitions/{$r->id}/order", $order)->assertSessionHasErrors('type');
        [$i15, $i18, $labor] = $r->items()->orderBy('id')->pluck('id')->all();
        $r->items()->whereKey([$i15, $i18])->update(['kind' => 'product']);
        $this->post("/requisitions/{$r->id}/order", $order)->assertSessionHasNoErrors();
        $receive = fn (array $lines) => $this->post('/inventory/entries', ['requisition_id' => $r->id, 'with_invoice' => false, 'currency' => 'PEN', 'branch_id' => $branch->id, 'date' => now()->toDateString(),
            'items' => array_map(fn ($l) => ['id' => $l[0], 'quantity' => $l[1], 'unit_cost' => 100], $lines)]);
        $receive([[$labor, 1]])->assertSessionHasErrors('items.0.id');
        $receive([[$i15, 4], [$i18, 2]])->assertSessionHasNoErrors();
        $this->assertNotNull($r->fresh()->received_at);
    }
}
