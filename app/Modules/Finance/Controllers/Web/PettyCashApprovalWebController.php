<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Finance\Models\PettyCashApprover;
use App\Modules\Finance\Models\PettyCashBatch;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Services\PaymentNotices;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Autorizar caja chica (informe de pruebas Esolutionsnet, HAL-06): cada importación la autoriza o rechaza el
 * responsable de su área en la empresa. Aquí mismo se designa a los responsables.
 */
class PettyCashApprovalWebController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $user = $this->viewer($request);
        $status = array_key_exists((string) $request->query('status'), PettyCashBatch::STATUSES) ? $request->query('status') : null;
        $admin = $user->hasPermission('signatories.manage');

        return Inertia::render('Finance/Pages/PettyCash/Approvals', [
            'batches' => PettyCashBatch::with(['department:id,name', 'branch:id,name', 'creator:id,first_name,last_name', 'reviewer:id,first_name,last_name'])
                ->withCount('expenses')->withSum('expenses', 'amount')->when($status, fn ($q) => $q->where('status', $status))
                ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('id')->paginate(20)->withQueryString()
                ->through(fn (PettyCashBatch $b) => $this->present($b, $user)),
            'status' => $status,
            'statuses' => PettyCashBatch::STATUSES,
            'can' => ['configure' => $admin, 'petty_cash' => $user->hasPermission('fixed_costs.manage')],
            'approvers' => PettyCashApprover::with(['user:id,first_name,last_name,status', 'department:id,name'])->get()
                ->map(fn (PettyCashApprover $a) => ['id' => $a->id, 'name' => $a->user?->full_name, 'department' => $a->department?->name])->sortBy('department')->values(),
            'departments' => $admin ? Department::where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            // Solo quien tiene el permiso en su rol puede ser responsable
            'users' => $admin ? SignatoryWebController::eligible()->where('role', '!=', 'employee')->orderBy('first_name')->get()
                ->filter(fn (User $u) => $u->hasPermission('petty_cash.authorize'))->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name])->values() : [],
        ]);
    }

    /** Movimientos de una importación, para revisarlos antes de decidir */
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $this->viewer($request);
        $batch = PettyCashBatch::with(['department', 'branch', 'creator', 'reviewer'])->withCount('expenses')->withSum('expenses', 'amount')->findOrFail($id);

        return response()->json($this->present($batch, $user) + [
            'rows' => $batch->expenses()->with(['vehicle:id,plate', 'responsible:id,first_name,last_name', 'billedTenant:id,company_name'])->orderBy('receipt_number')->get()
                ->map(fn (PettyCashExpense $e) => $e->only(['id', 'receipt_number', 'description', 'category', 'expense_type', 'payment_method', 'beneficiary']) + [
                    'date' => $e->date->format('d/m/Y'), 'amount' => (float) $e->amount, 'document' => trim("{$e->document_type} {$e->document_number}"),
                    'responsible' => $e->responsible?->full_name ?? $e->responsible_name, 'billed_company' => $e->billedTenant?->company_name, 'plate' => $e->vehicle?->plate,
                ]),
        ]);
    }

    public function review(Request $request, int $id): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['authorized', 'rejected'])],
            'reason'   => ['required_if:decision,rejected', 'nullable', 'string', 'max:255'],
            // Lo que tenía a la vista: si alguien corrigió un movimiento mientras tanto, lo revisa otra vez
            'count'    => ['required', 'integer'],
            'total'    => ['required', 'numeric'],
        ], ['reason.required_if' => 'Escribe el motivo del rechazo.'], ['reason' => 'el motivo']);
        $user = $request->user();

        $batch = DB::transaction(function () use ($id, $data, $user) {
            $batch = PettyCashBatch::lockForUpdate()->findOrFail($id);
            abort_if($batch->status !== 'pending', 422, 'Esta importación ya fue revisada.');
            abort_unless($batch->canBeReviewedBy($user), 403, 'Solo el responsable asignado a esa área puede autorizarla.');
            $rows = $batch->expenses()->lockForUpdate()->get(['id', 'amount', 'authorized_by_id']);
            if ($rows->isEmpty() || $rows->count() !== (int) $data['count'] || abs($rows->sum('amount') - (float) $data['total']) >= 0.005) {
                throw ValidationException::withMessages(['decision' => 'Los movimientos cambiaron mientras revisabas. Ciérrala y ábrela otra vez.']);
            }
            $batch->expenses()->update(['review_status' => $data['decision']]);
            if ($data['decision'] === 'authorized') {
                $batch->expenses()->whereNull('authorized_by_id')->update(['authorized_by_id' => $user->id]);
            }
            $batch->update(['status' => $data['decision'], 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'reason' => $data['reason'] ?? null]);

            return $batch;
        });
        $this->audit->log("petty_cash.import_{$batch->status}", $batch, ['rows' => (int) $data['count'], 'total' => (float) $data['total'], 'reason' => $batch->reason]);
        PaymentNotices::pettyCashBatch($batch, $user);

        return back()->with('success', $batch->status === 'authorized' ? 'Importación autorizada: ya cuenta en el saldo.' : 'Importación rechazada: no afecta el saldo.');
    }

    public function storeApprover(Request $request): RedirectResponse
    {
        abort_unless(current_tenant_id_or_null(), 422, 'Elige una empresa.');
        $data = $request->validate([
            'user_id' => ['required', 'integer', function ($attribute, $value, $fail) {
                $person = SignatoryWebController::eligible()->whereKey($value)->first();
                match (true) {
                    ! $person                                       => $fail('Elige una persona activa con acceso a esta empresa.'),
                    ! $person->hasPermission('petty_cash.authorize') => $fail('Su rol no puede autorizar caja chica: actívalo en Roles y permisos, para su rol o solo para esta persona.'),
                    default                                         => null,
                };
            }],
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('tenant_id', current_tenant_id_or_null())],
        ], [], ['user_id' => 'la persona', 'department_id' => 'el área']);
        $approver = PettyCashApprover::firstOrCreate(['department_id' => $data['department_id'] ?? null, 'user_id' => $data['user_id']]);
        if ($approver->wasRecentlyCreated) {
            $this->audit->log('petty_cash.approver_added', $approver, $approver->only(['user_id', 'department_id']));
        }

        return back()->with('success', 'Responsable asignado.');
    }

    public function destroyApprover(int $id): RedirectResponse
    {
        $approver = PettyCashApprover::findOrFail($id);
        $approver->delete();
        $this->audit->log('petty_cash.approver_removed', $approver, $approver->only(['user_id', 'department_id']));

        return back()->with('success', 'Responsable quitado.');
    }

    /** La ve quien autoriza y quien administra la caja chica */
    private function viewer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->hasPermission('petty_cash.authorize') || $user->hasPermission('fixed_costs.manage'), 403);

        return $user;
    }

    private function present(PettyCashBatch $b, User $user): array
    {
        $at = fn ($date) => $date?->timezone(tenant_timezone())->format('d/m/Y H:i');

        return [
            'id' => $b->id, 'status' => $b->status, 'department' => $b->department?->name, 'branch' => $b->branch?->name, 'cash_box' => $b->cash_box, 'file' => $b->file_name,
            'created_by' => $b->creator?->full_name, 'created_at' => $at($b->created_at), 'reviewed_by' => $b->reviewer?->full_name, 'reviewed_at' => $at($b->reviewed_at), 'reason' => $b->reason,
            'count' => (int) $b->expenses_count, 'total' => round((float) $b->expenses_sum_amount, 2),
            'can_review' => $b->canBeReviewedBy($user),
            'waiting_for' => $b->status === 'pending' ? PettyCashBatch::approversFor($b->department_id)->pluck('full_name') : [],
        ];
    }
}
