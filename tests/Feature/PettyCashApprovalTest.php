<?php

namespace Tests\Feature;

use App\Modules\Core\Models\Department;
use App\Modules\Finance\Models\PettyCashBatch;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Models\Signatory;
use App\Modules\Finance\Notifications\PettyCashBatchNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\CreatesTenants;
use Tests\TestCase;

/** Informe de pruebas Esolutionsnet, HAL-06: lo importado en caja chica espera al responsable de su área y empresa */
class PettyCashApprovalTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    public function test_only_the_assigned_person_authorizes_and_pending_or_rejected_never_counts(): void
    {
        Notification::fake();
        $this->seedRoles();
        [$acme, $other] = [$this->makeTenant('acme'), $this->makeTenant('other')];
        $accountant = $this->makeUser($acme, 'accountant');
        $admin = $this->makeUser($acme, 'company_admin');
        [$chief, $general, $outsider] = [$this->makeUser($acme, 'manager'), $this->makeUser($acme, 'manager'), $this->makeUser($other, 'manager')];
        $supervisor = $this->makeUser($acme, 'supervisor');
        Signatory::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'user_id' => $general->id, 'position' => 'Gerente', 'can_authorize' => true]);
        $branch = $this->makeBranch($acme, ['name' => 'AG. TRUJILLO']);
        $ops = Department::withoutGlobalScopes()->create(['tenant_id' => $acme->id, 'name' => 'Operaciones', 'is_active' => true]);
        $foreign = Department::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'name' => 'Ajena', 'is_active' => true]);
        $import = fn (string $number, float $amount, ?int $area) => $this->actingAs($accountant)->post('/petty-cash/import', ['cash_box' => 'CAJA EFECTIVO', 'branch_id' => $branch->id, 'department_id' => $area,
            'file' => UploadedFile::fake()->createWithContent('caja.csv', "FECHA,CLASIFICACION,MEDIO PAGO2,SERIE,NRO,RUC,GLOSA,RESPONSABLE,MONTO\n01/08/2026,OTROS GASTOS,EFECTIVO,F001,{$number},,Peaje,,{$amount}\n")]);
        $cash = fn () => $this->actingAs($accountant)->get('/petty-cash?month=2026-08');
        $review = fn ($user, PettyCashBatch $b, array $data) => $this->actingAs($user)->post("/petty-cash-approvals/{$b->id}/review", $data + ['count' => 1, 'total' => 100]);

        // El área es obligatoria y de la empresa
        $import('1', 100, null)->assertSessionHasErrors('department_id');
        $import('1', 100, $foreign->id)->assertSessionHasErrors('department_id');

        // Responsables: solo personas de la empresa cuyo rol puede autorizar; los designa quien administra las firmas
        $assign = fn ($user, $person, $area = null) => $this->actingAs($user)->post('/petty-cash-approvals/approvers', ['user_id' => $person->id, 'department_id' => $area]);
        $assign($accountant, $chief)->assertForbidden();
        $assign($admin, $supervisor)->assertSessionHasErrors('user_id');
        $assign($admin, $outsider)->assertSessionHasErrors('user_id');
        $assign($admin, $chief, $ops->id)->assertSessionHasNoErrors();
        $assign($admin, $chief, $ops->id)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('petty_cash_approvers', 1);

        // Importado: pendiente, visible y sin sumar en ningún lado
        $import('1', 100, $ops->id)->assertSessionHasNoErrors();
        $batch = PettyCashBatch::withoutGlobalScopes()->sole();
        Notification::assertSentTo($chief, PettyCashBatchNotice::class, fn ($n) => $n->title() === 'Caja chica por autorizar' && str_contains($n->body(), 'Operaciones · AG. TRUJILLO'));
        Notification::assertNotSentTo($general, PettyCashBatchNotice::class);
        $cash()->assertInertia(fn ($p) => $p->where('total', 0)->where('pending', 100)->where('balances', [])->where('by_box', [])->where('expenses.data.0.review_status', 'pending'));
        $import('1', 100, $ops->id)->assertSessionHasErrors('file'); // el mismo comprobante sigue siendo duplicado

        // Solo el responsable asignado (ni el apoderado general, ni el administrador, ni quien importó, ni otra empresa)
        foreach ([$general, $admin, $accountant] as $someone) {
            $review($someone, $batch, ['decision' => 'authorized'])->assertForbidden();
        }
        $review($supervisor, $batch, ['decision' => 'authorized'])->assertForbidden();
        $review($outsider, $batch, ['decision' => 'authorized'])->assertNotFound();
        $this->actingAs($outsider)->getJson("/petty-cash-approvals/{$batch->id}")->assertNotFound();
        $this->actingAs($supervisor)->get('/petty-cash-approvals')->assertForbidden();
        $this->actingAs($chief)->getJson("/petty-cash-approvals/{$batch->id}")->assertOk()->assertJson(['can_review' => true, 'count' => 1, 'total' => 100]);

        // Rechazar exige motivo; no suma, avisa a quien importó y el mismo comprobante se puede volver a subir
        $review($chief, $batch, ['decision' => 'rejected'])->assertSessionHasErrors('reason');
        $review($chief, $batch, ['decision' => 'rejected', 'reason' => 'Falta el voucher'])->assertSessionHasNoErrors();
        Notification::assertSentTo($accountant, PettyCashBatchNotice::class, fn ($n) => str_contains($n->body(), 'Falta el voucher'));
        $cash()->assertInertia(fn ($p) => $p->where('total', 0)->where('pending', 0)->where('balances', []));
        $review($chief, $batch, ['decision' => 'authorized'])->assertStatus(422);
        $import('1', 100, $ops->id)->assertSessionHasNoErrors();
        $second = PettyCashBatch::withoutGlobalScopes()->latest('id')->first();

        // Autorizar: si cambió mientras se revisaba, se vuelve a mirar; autorizado, cuenta y su monto ya no se toca
        $review($chief, $second, ['decision' => 'authorized', 'total' => 90])->assertSessionHasErrors('decision');
        $review($chief, $second, ['decision' => 'authorized'])->assertSessionHasNoErrors();
        $cash()->assertInertia(fn ($p) => $p->where('total', 100)->where('pending', 0)->where('balances.0.balance', -100)->where('expenses.data.0.authorized_by_name', $chief->full_name));
        $expense = PettyCashExpense::withoutGlobalScopes()->where('petty_cash_batch_id', $second->id)->sole();
        $edit = ['date' => '2026-08-01', 'branch_id' => $branch->id, 'cash_box' => 'CAJA EFECTIVO', 'payment_method' => 'EFECTIVO', 'currency' => 'PEN', 'movement' => 'EGRESO', 'expense_type' => 'OTROS GASTOS',
            'category' => 'OTROS GASTOS', 'document_type' => $expense->document_type, 'document_number' => $expense->document_number, 'description' => 'Peaje Virú'];
        $this->actingAs($accountant)->post("/petty-cash/{$expense->id}", $edit + ['amount' => 500])->assertSessionHasErrors('amount');
        $this->post("/petty-cash/{$expense->id}", $edit + ['amount' => 100])->assertSessionHasNoErrors();
        $this->assertSame(['Peaje Virú', '100.00'], [$expense->fresh()->description, $expense->fresh()->amount]);

        // Sin responsable del área autoriza el de todas; aquí, a falta de ambos, el apoderado que autoriza pagos
        $this->actingAs($admin)->delete('/petty-cash-approvals/approvers/' . \App\Modules\Finance\Models\PettyCashApprover::withoutGlobalScopes()->value('id'))->assertSessionHasNoErrors();
        $import('2', 100, $ops->id)->assertSessionHasNoErrors();
        $review($general, PettyCashBatch::withoutGlobalScopes()->latest('id')->first(), ['decision' => 'authorized'])->assertSessionHasNoErrors();
    }
}
