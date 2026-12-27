<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Core\Support\SpreadsheetRows;
use App\Modules\Finance\Models\AssetTransfer;
use App\Modules\Finance\Models\DocumentSequence;
use App\Modules\Finance\Models\FixedAsset;
use App\Modules\Finance\Services\PaymentNotices;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Activos fijos (informe de pruebas Esolutionsnet, HAL-11): ficha, inventario por sede y traslados con confirmación de
 * recepción. Con assets.manage se administran todos; con assets.receive se ven los de las sedes a cargo y se confirma lo que llega.
 */
class AssetWebController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response|BinaryFileResponse
    {
        $user = $request->user();
        $manage = $user->hasPermission('assets.manage');
        $branchId = $request->integer('branch') ?: null;
        $status = array_key_exists((string) $request->query('status'), FixedAsset::STATUSES) ? $request->query('status') : null;
        $search = trim((string) $request->query('search'));
        // Lo dado de baja no es inventario: se ve solo al filtrarlo
        $inventory = fn () => $this->visible($user)->when($status, fn ($q) => $q->where('status', $status), fn ($q) => $q->where('status', '!=', 'retired'))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => collect(['code', 'name', 'brand', 'model', 'serial', 'sku'])->each(fn ($c) => $w->orWhere($c, 'like', "%{$search}%"))));
        $list = $inventory()->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->with(['branch:id,name', 'department:id,name', 'employee:id,first_name,last_name', 'vehicle:id,plate', 'pendingTransfer.to:id,name'])->orderBy('name')->orderBy('code');

        if ($request->boolean('export')) {
            $path = tempnam(sys_get_temp_dir(), 'af') . '.xlsx';
            SpreadsheetRows::export($path, 'Activos fijos', ['Código', 'Descripción', 'Marca', 'Modelo', 'Serie', 'Estado', 'Sede', 'Área', 'Responsable', 'Placa', 'Adquirido el', 'Costo S/', 'En camino a', 'Observaciones'],
                $list->limit(10000)->get()->map(fn (FixedAsset $a) => [$a->code, $a->name, $a->brand, $a->model, $a->serial, FixedAsset::STATUSES[$a->status], $a->branch?->name, $a->department?->name,
                    $a->employee?->full_name, $a->vehicle?->plate, $a->acquired_at?->format('d/m/Y'), (float) $a->cost, $a->pendingTransfer?->to?->name, $a->notes]));

            return response()->download($path, 'activos-fijos.xlsx')->deleteFileAfterSend();
        }

        $counts = $inventory()->toBase()->selectRaw('branch_id, count(*) as n')->groupBy('branch_id')->pluck('n', 'branch_id');
        $branches = Branch::orderBy('name')->get(['id', 'name']);

        return Inertia::render('Finance/Pages/Assets/Index', [
            'assets'   => $list->paginate(50)->withQueryString()->through(fn (FixedAsset $a) => $this->present($a)),
            // Cuántos hay en cada sede con los filtros puestos
            'by_branch' => $branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name, 'count' => (int) ($counts[$b->id] ?? 0)])->where('count', '>', 0)->values(),
            'total'    => (int) $counts->sum(),
            'pending'  => $this->visibleTransfers($user)->where('status', 'pending')->with(['asset:id,code,name,serial', 'from:id,name', 'to:id,name', 'employee:id,first_name,last_name', 'sender:id,first_name,last_name'])
                ->orderBy('sent_at')->limit(200)->get()->map(fn (AssetTransfer $t) => $this->presentTransfer($t) + ['asset' => $t->asset?->only(['code', 'name', 'serial']),
                    'can_receive' => $t->canBeReceivedBy($user), 'can_cancel' => $manage]),
            'filters'  => ['branch' => $branchId, 'status' => $status, 'search' => $search],
            'statuses' => FixedAsset::STATUSES,
            'can'      => ['manage' => $manage],
            'branches' => $branches,
            'departments' => $manage ? Department::where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'people'   => $manage ? SignatoryWebController::eligible()->orderBy('first_name')->orderBy('last_name')->limit(2000)->get(['id', 'first_name', 'last_name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name]) : [],
        ]);
    }

    /** Ficha: los datos del activo, de dónde salió y su historial de traslados */
    public function show(Request $request, int $id): JsonResponse
    {
        $asset = $this->visible($request->user())->with(['branch', 'department', 'employee', 'vehicle', 'movement.branch', 'pendingTransfer.to',
            'transfers' => fn ($q) => $q->with(['from', 'to', 'employee', 'sender', 'closer'])])->findOrFail($id);

        return response()->json($this->present($asset) + [
            'origin'    => $asset->movement ? "Salida de almacén {$asset->movement->branch?->name} del {$asset->movement->date->format('d/m/Y')}" : 'Registro manual',
            'transfers' => $asset->transfers->map(fn (AssetTransfer $t) => $this->presentTransfer($t)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($tenant = Tenant::find(current_tenant_id_or_null()), 422, 'Elige una empresa.');
        $data = $this->validated($request);
        $asset = DB::transaction(function () use ($data, $tenant) {
            // Sin código propio, el correlativo de su sede: el mismo de los activos que salen del almacén
            $data['code'] ??= $this->nextCode($tenant, Branch::findOrFail($data['branch_id']));

            return FixedAsset::create($data);
        });
        $this->audit->log('asset.created', $asset, $asset->only(['code', 'name']));

        return back()->with('success', "Activo {$asset->code} registrado.");
    }

    public function update(Request $request, int $id): RedirectResponse
    {
        $asset = FixedAsset::findOrFail($id);
        $data = $this->validated($request, $asset);
        DB::transaction(function () use ($asset, $data) {
            FixedAsset::whereKey($asset->id)->lockForUpdate()->first();
            abort_if($data['status'] === 'retired' && $asset->pendingTransfer()->exists(), 422, 'Está en camino a otra sede: confirma o anula el traslado antes de darlo de baja.');
            $asset->update($data);
        });
        $this->audit->log('asset.updated', $asset, ['code' => $asset->code, 'status' => FixedAsset::STATUSES[$asset->status]]);

        return back()->with('success', "Activo {$asset->code} actualizado.");
    }

    /** Envía el activo a otra sede. Sigue en el inventario de origen hasta que el destino confirme */
    public function transfer(Request $request, int $id): RedirectResponse
    {
        $asset = FixedAsset::findOrFail($id);
        $data = $request->validate([
            'to_branch_id' => ['required', Rule::exists('branches', 'id')->where('tenant_id', $asset->tenant_id)->whereNull('deleted_at'), Rule::notIn([$asset->branch_id])],
            'sent_at'      => ['required', 'date', 'before_or_equal:' . now(tenant_timezone())->toDateString()],
            'employee_id'  => ['required', 'integer', $this->person()],
            'notes'        => ['nullable', 'string', 'max:250'],
        ], ['to_branch_id.not_in' => 'El activo ya está en esa sede.', 'sent_at.before_or_equal' => 'La fecha no puede ser futura.'],
            ['to_branch_id' => 'la sede de destino', 'sent_at' => 'la fecha', 'employee_id' => 'el responsable en el destino']);

        $transfer = DB::transaction(function () use ($asset, $data, $request) {
            $asset = FixedAsset::lockForUpdate()->findOrFail($asset->id);
            abort_if($asset->status === 'retired', 422, 'El activo está de baja.');
            abort_if($asset->pendingTransfer()->exists(), 422, 'El activo ya está en camino a otra sede.');

            return $asset->transfers()->create($data + ['tenant_id' => $asset->tenant_id, 'from_branch_id' => $asset->branch_id, 'sent_by' => $request->user()->id])->refresh();
        });
        $this->logTransfer('asset.transfer_sent', $transfer);
        PaymentNotices::assetTransfer($transfer, $request->user());

        return back()->with('success', "Traslado registrado: {$asset->code} cambia de sede cuando {$transfer->to->name} confirme que lo recibió.");
    }

    /** El destino confirma: recién aquí el activo sale del inventario de origen y pasa al suyo, con su nuevo responsable */
    public function receive(Request $request, int $id): RedirectResponse
    {
        $transfer = $this->close($request, $id, 'received');

        return back()->with('success', "{$transfer->asset->code} recibido: ya está en el inventario de {$transfer->to->name}.");
    }

    public function cancel(Request $request, int $id): RedirectResponse
    {
        $transfer = $this->close($request, $id, 'cancelled');

        return back()->with('success', "Traslado anulado: {$transfer->asset->code} sigue en " . ($transfer->from?->name ?? 'su sede') . '.');
    }

    private function close(Request $request, int $id, string $status): AssetTransfer
    {
        $data = $request->validate(['closing_notes' => ['nullable', 'string', 'max:250']], [], ['closing_notes' => 'la observación']);
        $user = $request->user();
        $transfer = DB::transaction(function () use ($id, $status, $data, $user) {
            $transfer = $this->visibleTransfers($user)->lockForUpdate()->findOrFail($id);
            abort_if($transfer->status !== 'pending', 422, 'Ese traslado ya se cerró. Actualiza la pantalla.');
            if ($status === 'received') {
                abort_unless($transfer->canBeReceivedBy($user), 403, 'La recepción la confirma quien recibe en la sede de destino, no quien envía.');
                abort_unless($transfer->to_branch_id, 422, 'La sede de destino ya no existe: anula el traslado.');
                $transfer->asset->update(['branch_id' => $transfer->to_branch_id, 'employee_id' => $transfer->employee_id ?? $transfer->asset->employee_id]);
            }
            $transfer->update(['status' => $status, 'closed_by' => $user->id, 'closed_at' => now(), 'closing_notes' => $data['closing_notes'] ?? null]);

            return $transfer;
        });
        $this->logTransfer("asset.transfer_{$status}", $transfer);
        PaymentNotices::assetTransfer($transfer, $user);

        return $transfer;
    }

    /** Todos, o los de las sedes a cargo y los que esta persona tiene asignados */
    private function visible(User $user): Builder
    {
        $this->authorizeViewer($user);

        return FixedAsset::query()->when(! $user->hasPermission('assets.manage'), fn ($q) => $q->where(fn ($w) => $w->where('employee_id', $user->id)
            ->orWhereIn('branch_id', Branch::supervisedBy($user)->select('id'))));
    }

    private function visibleTransfers(User $user): Builder
    {
        $this->authorizeViewer($user);

        return AssetTransfer::query()->when(! $user->hasPermission('assets.manage'), function ($q) use ($user) {
            $mine = Branch::supervisedBy($user)->pluck('id');
            $q->where(fn ($w) => $w->where('employee_id', $user->id)->orWhereIn('to_branch_id', $mine)->orWhereIn('from_branch_id', $mine));
        });
    }

    private function authorizeViewer(User $user): void
    {
        abort_unless($user->hasPermission('assets.manage') || $user->hasPermission('assets.receive'), 403);
    }

    private function validated(Request $request, ?FixedAsset $asset = null): array
    {
        $request->merge(['code' => Str::upper(trim((string) $request->input('code'))) ?: null]);

        $data = $request->validate([
            'code'          => [$asset ? 'required' : 'nullable', 'string', 'max:60', Rule::unique('fixed_assets', 'code')->where('tenant_id', current_tenant_id_or_null())->ignore($asset?->id)],
            'name'          => ['required', 'string', 'max:150'],
            'brand'         => ['nullable', 'string', 'max:60'],
            'model'         => ['nullable', 'string', 'max:60'],
            'serial'        => ['nullable', 'string', 'max:100'],
            'status'        => ['required', Rule::in(array_keys(FixedAsset::STATUSES))],
            // La sede de un activo registrado cambia solo con un traslado recibido
            'branch_id'     => [$asset?->branch_id ? 'exclude' : 'required', Rule::exists('branches', 'id')->where('tenant_id', current_tenant_id_or_null())->whereNull('deleted_at')],
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('tenant_id', current_tenant_id_or_null())],
            'employee_id'   => ['required', 'integer', $asset && $request->integer('employee_id') === $asset->employee_id ? 'integer' : $this->person()],
            'acquired_at'   => ['nullable', 'date', 'before_or_equal:' . now(tenant_timezone())->toDateString()],
            'cost'          => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'notes'         => ['nullable', 'string', 'max:250'],
        ], ['code.unique' => 'Ese código ya es de otro activo.', 'acquired_at.before_or_equal' => 'La fecha no puede ser futura.'],
            ['code' => 'el código', 'name' => 'la descripción', 'serial' => 'la serie', 'status' => 'el estado', 'branch_id' => 'la sede', 'department_id' => 'el área', 'employee_id' => 'el responsable', 'cost' => 'el costo']);
        $data['cost'] ??= 0;

        return $data;
    }

    private function person(): \Closure
    {
        return fn ($attribute, $value, $fail) => SignatoryWebController::eligible()->whereKey($value)->exists() ? null : $fail('Elige un colaborador activo de la empresa.');
    }

    /** El siguiente correlativo libre: alguien pudo escribir a mano un código con la misma forma */
    private function nextCode(Tenant $tenant, Branch $branch): string
    {
        do {
            [, $code] = DocumentSequence::next($tenant, 'AF', DocumentSequence::seriesFor($branch, $tenant), (int) now(tenant_timezone())->format('Y'));
        } while (FixedAsset::where('code', $code)->exists());

        return $code;
    }

    private function logTransfer(string $action, AssetTransfer $t): void
    {
        $this->audit->log($action, $t, ['code' => $t->asset->code, 'from' => $t->from?->name, 'to' => $t->to?->name, 'employee' => $t->employee?->full_name]);
    }

    private function present(FixedAsset $a): array
    {
        return $a->only(['id', 'code', 'name', 'brand', 'model', 'serial', 'status', 'branch_id', 'department_id', 'employee_id', 'notes']) + [
            'branch' => $a->branch?->name, 'department' => $a->department?->name, 'employee' => $a->employee?->full_name, 'plate' => $a->vehicle?->plate,
            'acquired_at' => $a->acquired_at?->toDateString(), 'cost' => (float) $a->cost, 'moving_to' => $a->pendingTransfer?->to?->name,
        ];
    }

    private function presentTransfer(AssetTransfer $t): array
    {
        return $t->only(['id', 'status', 'notes', 'closing_notes']) + [
            'from' => $t->from?->name, 'to' => $t->to?->name, 'sent_at' => $t->sent_at->format('d/m/Y'), 'sent_by' => $t->sender?->full_name, 'employee' => $t->employee?->full_name,
            'closed_by' => $t->closer?->full_name, 'closed_at' => $t->closed_at?->timezone(tenant_timezone())->format('d/m/Y H:i'),
        ];
    }
}
