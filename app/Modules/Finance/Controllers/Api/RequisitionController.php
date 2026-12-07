<?php

namespace App\Modules\Finance\Controllers\Api;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\User;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Services\RequisitionIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * Requerimientos desde la app: el colaborador escribe la glosa y elige dónde se entrega; empresa, agencia,
 * correo y cargo salen de su cuenta. Se aprueban en el panel y logística detalla los productos.
 */
class RequisitionController extends Controller
{
    /** Los míos (registrados por mí o a mi nombre); sin permiso especial: el aviso de su estado abre esta lista */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = Requisition::whereNull('payroll_concept')->where('is_direct_payment', false)->whereNull('fixed_cost_id')
            ->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('requester_id', $user->id))
            ->latest('id')->paginate(20);

        return response()->json([
            'success' => true,
            'data'    => collect($page->items())->map(fn (Requisition $r) => $this->present($r)),
            'meta'    => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /** Lo que la app ya sabe de él y los lugares de entrega */
    public function options(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['success' => true, 'data' => [
            'company'  => $user->tenant?->company_name,
            'name'     => $user->full_name,
            'email'    => $user->email,
            'position' => $user->position,
            'agencies' => $this->agencies($user)->map(fn (Branch $b) => ['name' => $b->name, 'address' => $b->address, 'place' => RequisitionIntake::place($b)])->values(),
            'places'   => RequisitionIntake::addresses((int) $user->tenant_id)->pluck('place'),
        ]]);
    }

    public function store(Request $request, RequisitionIntake $intake): JsonResponse
    {
        $user = $request->user();
        $agencies = $this->agencies($user);
        $data = $request->validate([
            'detail'         => ['required', 'string', 'min:5', 'max:1000'],
            'agency'         => [$agencies->isEmpty() ? 'nullable' : 'required', 'string', Rule::in($agencies->pluck('name')->all())],
            'delivery_place' => ['nullable', 'string', 'max:255'],
        ], ['agency.required' => 'Elige la agencia.', 'agency.in' => 'Elige una agencia de la lista.'],
            ['detail' => 'la glosa', 'delivery_place' => 'el lugar de entrega']);
        $branch = $agencies->firstWhere('name', $data['agency'] ?? null);

        // Sin señal la app puede reintentar el mismo envío: no se registra dos veces
        $requisition = Cache::lock("requisition-app:{$user->id}", 20)->block(10, fn () => Requisition::where('user_id', $user->id)
            ->where('stage', 'requested')->where('detail', $data['detail'])->where('agency', $branch?->name)
            ->where('created_at', '>=', now()->subMinutes(5))->first()
            ?? $intake->register([
                'requested_at' => now(tenant_timezone()), 'detail' => $data['detail'], 'requester_id' => $user->id, 'email' => $user->email,
                'agency' => $branch?->name, 'site' => $branch?->address ? mb_substr($branch->address, 0, 255) : null,
                'delivery_place' => $data['delivery_place'] ?? ($branch ? RequisitionIntake::place($branch) : null),
                'priority' => 'NORMAL', 'is_express' => false,
            ] + RequisitionIntake::person($user), $user, via: 'app'));

        return response()->json(['success' => true, 'message' => "Requerimiento {$requisition->code()} registrado.", 'data' => $this->present($requisition)], 201);
    }

    /** Las suyas (la principal primero); quien no tiene agencia asignada elige entre las de la empresa */
    private function agencies(User $user): Collection
    {
        $own = $user->branches()->where('branches.is_active', true)->orderByDesc('employee_branch.is_primary')->orderBy('branches.name')->get();
        if ($own->isEmpty() && $user->assignedBranch?->is_active) {
            $own = collect([$user->assignedBranch]);
        }

        return $own->isNotEmpty() ? $own : Branch::where('tenant_id', $user->tenant_id)->where('is_active', true)->orderBy('name')->get();
    }

    private function present(Requisition $r): array
    {
        return [
            'id' => $r->id, 'code' => $r->code(), 'detail' => $r->detail, 'agency' => $r->agency, 'delivery_place' => $r->delivery_place,
            'requested_at' => $r->requested_at?->toDateString(), 'stage' => $r->stage, 'stage_label' => Requisition::STAGES[$r->stage][0] ?? $r->stage,
            'reviewed_by' => $r->reviewed_by, 'notes' => $r->notes,
        ];
    }
}
