<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Department;
use App\Modules\Core\Models\User;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Finance\Models\DocumentSequence;
use App\Modules\Finance\Models\FixedAsset;
use App\Modules\Finance\Models\Product;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\StockMovement;
use App\Modules\Finance\Models\StockUnit;
use App\Modules\Finance\Models\Supplier;
use App\Modules\Finance\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Almacén (el almacén es la sede): stock por producto, kardex valorizado por costo promedio,
 * y salidas con su destino. Las entradas (factura, OC, ajuste) están en StockEntryWebController.
 */
class InventoryWebController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): Response
    {
        $branchId = $request->integer('branch') ?: null;
        $search = trim((string) $request->query('search'));

        // Saldo vigente = último movimiento de cada producto/almacén (una sola consulta)
        $latest = StockMovement::query()->selectRaw('max(id)')->groupBy('product_id', 'branch_id');
        $stock = StockMovement::with(['product:id,name,unit', 'branch:id,name'])->whereIn('id', $latest)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($search !== '', fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%")))
            ->get()->sortBy(fn ($m) => $m->product?->name)->values()
            ->map(fn (StockMovement $m) => [
                'product_id' => $m->product_id, 'product' => $m->product?->name, 'unit' => $m->product?->unit,
                'branch_id' => $m->branch_id, 'branch' => $m->branch?->name, 'quantity' => (float) $m->balance_quantity,
                'unit_cost' => (float) $m->balance_unit_cost, 'total' => (float) $m->balance_total, 'last_date' => $m->date?->format('d/m/Y'),
            ]);

        $kardex = null;
        if ($request->filled(['product', 'branch'])) {
            $kardex = StockMovement::with(['requisition:id,code,series,number,purchase_order_number', 'vehicle:id,plate', 'user:id,first_name,last_name',
                'invoice.supplier:id,name', 'employee:id,first_name,last_name', 'department:id,name', 'unitsIn:id,in_movement_id,serial', 'unitsOut:id,out_movement_id,serial', 'assets:id,stock_movement_id,code'])
                ->where(['product_id' => $request->integer('product'), 'branch_id' => $branchId])->orderBy('id')->limit(500)->get()
                ->map(fn (StockMovement $m) => [
                    ...$m->only(['id', 'type', 'reference', 'notes', 'sku', 'brand', 'model']), 'date' => $m->date?->format('d/m/Y'),
                    'quantity' => (float) $m->quantity, 'unit_cost' => (float) $m->unit_cost, 'total_cost' => (float) $m->total_cost,
                    'balance_quantity' => (float) $m->balance_quantity, 'balance_unit_cost' => (float) $m->balance_unit_cost, 'balance_total' => (float) $m->balance_total,
                    'order' => $m->requisition?->purchase_order_number, 'requisition_id' => $m->requisition_id, 'plate' => $m->vehicle?->plate, 'user' => $m->user?->full_name,
                    'requisition' => $m->requisition?->code(), 'invoice' => $m->invoice?->document(), 'supplier' => $m->invoice?->supplier?->name,
                    'destination' => StockMovement::DESTINATIONS[$m->destination] ?? null, 'employee' => $m->employee?->full_name, 'department' => $m->department?->name,
                    'serials' => ($m->type === 'in' ? $m->unitsIn : $m->unitsOut)->pluck('serial'), 'assets' => $m->assets->pluck('code'),
                ]);
        }

        return Inertia::render('Finance/Pages/Inventory/Index', [
            'stock'    => $stock,
            'kardex'   => $kardex,
            'filters'  => ['branch' => $branchId, 'product' => $request->integer('product') ?: null, 'search' => $search],
            'branches' => Branch::orderBy('name')->get(['id', 'name']),
            'products' => Product::orderBy('name')->limit(2000)->get(['id', 'name', 'unit']),
            'vehicles' => Vehicle::where('is_active', true)->orderBy('plate')->get(['id', 'plate']),
            'suppliers' => Supplier::where('is_active', true)->orderBy('name')->limit(1000)->get(['id', 'name', 'ruc']),
            // Quién puede recibir una salida, con su área
            'people'   => SignatoryWebController::eligible()->orderBy('first_name')->orderBy('last_name')->limit(2000)->get(['id', 'first_name', 'last_name', 'tenant_id', 'department_id'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->full_name, 'department_id' => $u->department_id]),
            'departments' => Department::where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'destinations' => StockMovement::DESTINATIONS,
            'units'    => RequisitionWebController::options()['units'],
            'receiving' => $request->filled('receive') ? $this->receiving($request->integer('receive')) : null,
            'pending'  => Requisition::receivable()
                ->orderBy('ordered_at')->limit(100)->get(['id', 'code', 'series', 'number', 'purchase_order_number', 'detail'])
                ->map(fn (Requisition $r) => ['id' => $r->id, 'code' => $r->code(), 'order' => $r->purchase_order_number, 'detail' => $r->detail]),
        ]);
    }

    /**
     * Consulta de compras por producto (FrmConsultar): cada OC/OS emitida que lo incluye, con
     * proveedor, placa, cantidad y costo unitario. El costo sale del kardex si ya se recibió;
     * si no, se estima prorrateando el monto de la orden por cantidad.
     */
    public function purchases(Request $request): Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $search = trim((string) $request->query('search'));
        $productId = $request->integer('product') ?: null;
        $products = Product::when($search !== '', fn ($q) => $q->where('name', 'like', "%{$search}%"))
            ->orderBy('name')->limit(50)->get(['id', 'name', 'unit', 'classification']);

        $rows = collect();
        if ($productId) {
            $items = \App\Modules\Finance\Models\RequisitionItem::with(['requisition' => fn ($q) => $q->with(['supplier:id,name,ruc', 'items:id,requisition_id,quantity'])])
                ->where('product_id', $productId)
                ->whereHas('requisition', fn ($q) => $q->whereIn('stage', ['ordered', 'paid'])->whereNull('payroll_concept'))
                ->get();
            // Costo real recibido por orden (una consulta para todas)
            $received = StockMovement::where(['product_id' => $productId, 'type' => 'in'])->whereIn('requisition_id', $items->pluck('requisition_id'))
                ->selectRaw('requisition_id, sum(total_cost) as total, sum(quantity) as qty')->groupBy('requisition_id')->get()->keyBy('requisition_id');

            $rows = $items->map(function ($item) use ($received) {
                $r = $item->requisition;
                $kardex = $received[$r->id] ?? null;
                $orderQty = (float) $r->items->sum('quantity');
                // Costo: el del kardex; si no, el precio de la línea de la OC (con su descuento); si la OC no lo trae, prorrateo del total
                $unit = $kardex && (float) $kardex->qty > 0
                    ? round((float) $kardex->total / (float) $kardex->qty, 4)
                    : ($item->subtotal !== null && (float) $item->quantity > 0 ? round((float) $item->subtotal / (float) $item->quantity, 4)
                        : ($orderQty > 0 ? round((float) $r->amount / $orderQty, 4) : 0));

                return [
                    'requisition_id' => $r->id, 'date' => $r->ordered_at?->timezone(tenant_timezone())->format('d/m/Y'), 'sort' => $r->ordered_at?->timestamp,
                    'order' => $r->orderNumber(), 'supplier' => $r->supplier?->name, 'ruc' => $r->supplier?->ruc, 'plate' => $r->plate,
                    'quantity' => (float) $item->quantity, 'unit_cost' => $unit, 'total' => round($unit * (float) $item->quantity, 2),
                    'currency' => $r->currency, 'source' => $kardex ? 'kardex' : ($item->subtotal !== null ? 'precio' : 'orden'),
                ];
            })->sortByDesc('sort')->values();
        }

        if ($request->boolean('export') && $productId) {
            $path = tempnam(sys_get_temp_dir(), 'cmp') . '.xlsx';
            \App\Modules\Core\Support\SpreadsheetRows::export($path, 'Compras', ['Fecha', 'Orden', 'Proveedor', 'RUC', 'Placa', 'Cantidad', 'Costo unitario', 'Total', 'Moneda', 'Fuente del costo'],
                $rows->map(fn ($x) => [$x['date'], $x['order'], $x['supplier'], $x['ruc'], $x['plate'], $x['quantity'], $x['unit_cost'], $x['total'], $x['currency'],
                    ['kardex' => 'Kardex', 'precio' => 'Precio de la OC', 'orden' => 'Prorrateo de la orden'][$x['source']]]));

            return response()->download($path, 'compras-producto-' . $productId . '.xlsx')->deleteFileAfterSend();
        }

        return Inertia::render('Finance/Pages/Purchases/ByProduct', [
            'products' => $products,
            'product'  => $productId ? Product::find($productId)?->only(['id', 'name', 'unit', 'classification']) : null,
            'rows'     => $rows,
            'summary'  => ['quantity' => round($rows->sum('quantity'), 3), 'total' => round($rows->where('currency', 'PEN')->sum('total'), 2),
                'min' => $rows->min('unit_cost'), 'max' => $rows->max('unit_cost')],
            'filters'  => ['search' => $search, 'product' => $productId],
        ]);
    }

    /** Lo que hay de un producto en un almacén: cantidad y unidades con número de serie, para elegir cuáles salen */
    public function units(Request $request): JsonResponse
    {
        $where = ['product_id' => $request->integer('product'), 'branch_id' => $request->integer('branch')];

        return response()->json([
            'quantity' => (float) (StockMovement::where($where)->latest('id')->value('balance_quantity') ?? 0),
            'units'    => StockUnit::inStock()->where($where)->with('entry:id,sku,brand,model')->orderBy('id')->limit(500)->get()
                ->map(fn (StockUnit $u) => ['id' => $u->id, 'serial' => $u->serial, 'detail' => implode(' · ', array_filter([$u->entry?->brand, $u->entry?->model, $u->entry?->sku]))]),
        ]);
    }

    /**
     * Salida (HAL-09): descuenta del stock al costo promedio y deja quién recibe, área, placa si corresponde y
     * cómo sale el bien. Como activo fijo crea un registro por unidad.
     */
    public function store(Request $request): RedirectResponse
    {
        $tenant = current_tenant_id_or_null();
        abort_unless($tenant, 422, 'Elige una empresa.');
        $data = $request->validate([
            'product_id'    => ['required', Rule::exists('products', 'id')->where('tenant_id', $tenant)],
            'branch_id'     => ['required', Rule::exists('branches', 'id')->where('tenant_id', $tenant)->whereNull('deleted_at')],
            'date'          => ['required', 'date', 'before_or_equal:today'],
            'quantity'      => ['required', 'numeric', 'min:0.001', 'max:99999999'],
            'destination'   => ['required', Rule::in(array_keys(StockMovement::DESTINATIONS))],
            'employee_id'   => ['required', 'integer', fn ($attr, $value, $fail) => SignatoryWebController::eligible()->whereKey($value)->exists() ? null : $fail('Elige un colaborador activo de la empresa.')],
            'department_id' => [Rule::requiredIf(fn () => Department::where('is_active', true)->exists()), 'nullable', Rule::exists('departments', 'id')->where('tenant_id', $tenant)],
            'vehicle_id'    => ['nullable', Rule::exists('vehicles', 'id')->where('tenant_id', $tenant)->whereNull('deleted_at')],
            'reference'     => ['nullable', 'required_if:destination,other', 'string', 'max:100'],
            'notes'         => ['nullable', 'string', 'max:250'],
            'unit_ids'      => ['nullable', 'array', 'max:500'],
            'unit_ids.*'    => ['integer', 'distinct'],
        ], ['reference.required_if' => 'Indica el motivo de la salida.'],
            ['product_id' => 'el producto', 'branch_id' => 'el almacén', 'quantity' => 'la cantidad', 'destination' => 'el tipo de destino', 'employee_id' => 'el colaborador que recibe', 'department_id' => 'el área de destino']);
        $qty = round((float) $data['quantity'], 3);
        if ($data['destination'] === 'asset' && ($qty !== floor($qty) || $qty > 100)) {
            throw ValidationException::withMessages(['quantity' => 'Un activo fijo sale por unidades enteras (hasta 100 por salida).']);
        }

        [$movement, $codes] = DB::transaction(function () use ($data, $qty, $request, $tenant) {
            $movement = StockMovement::record(['type' => 'out', 'tenant_id' => $tenant, 'user_id' => $request->user()->id] + array_diff_key($data, ['unit_ids' => 1]));
            $units = $this->takeUnits($movement, $data['unit_ids'] ?? []);

            return [$movement, $data['destination'] === 'asset' ? $this->registerAssets($movement, $units, (int) $qty) : []];
        });
        $this->audit->log('stock.out', $movement, ['product' => $movement->product?->name, 'quantity' => $qty, 'destination' => StockMovement::DESTINATIONS[$data['destination']],
            'employee' => $movement->employee?->full_name] + ($codes ? ['assets' => implode(', ', $codes)] : []));

        return back()->with('success', $codes ? 'Salida registrada. Activo fijo creado: ' . implode(', ', array_slice($codes, 0, 5)) . (count($codes) > 5 ? '…' : '') . '.' : 'Salida registrada.');
    }

    /** Unidades con serie que salen. Si no alcanza lo que no tiene serie, hay que decir cuáles se van */
    private function takeUnits(StockMovement $movement, array $ids): Collection
    {
        $qty = (float) $movement->quantity;
        $inStock = StockUnit::inStock()->where(['product_id' => $movement->product_id, 'branch_id' => $movement->branch_id])->with('entry')->lockForUpdate()->get();
        $units = $inStock->whereIn('id', $ids)->values();
        $withoutSerial = round((float) $movement->balance_quantity + $qty - $inStock->count(), 3);
        $error = match (true) {
            $units->count() !== count($ids) => 'Una de las series ya salió. Actualiza la pantalla.',
            $units->count() > $qty          => 'Marcaste más series que la cantidad que sale.',
            $qty - $units->count() > $withoutSerial + 0.0005 => 'Marca las series que salen: ' . ($withoutSerial > 0 ? "solo hay {$withoutSerial} sin número de serie." : 'todo lo que hay tiene número de serie.'),
            default => null,
        };
        if ($error) {
            throw ValidationException::withMessages(['unit_ids' => $error]);
        }
        StockUnit::whereKey($units->modelKeys())->update(['out_movement_id' => $movement->id]);

        return $units;
    }

    /** @return array<int, string> códigos creados */
    private function registerAssets(StockMovement $movement, Collection $units, int $quantity): array
    {
        $series = DocumentSequence::seriesFor($movement->branch, $movement->branch->tenant);
        // Sin serie no se sabe de qué ingreso es: SKU, marca y modelo solo si todas las entradas del producto son iguales
        $lots = StockMovement::where(['product_id' => $movement->product_id, 'branch_id' => $movement->branch_id, 'type' => 'in'])->distinct()->get(['sku', 'brand', 'model']);
        $codes = [];
        for ($i = 0; $i < $quantity; $i++) {
            $unit = $units[$i] ?? null;
            $origin = $unit?->entry ?? ($lots->count() === 1 ? $lots->first() : null);
            [, $code] = DocumentSequence::next($movement->branch->tenant, 'AF', $series, (int) $movement->date->format('Y'));
            FixedAsset::create([
                'tenant_id' => $movement->tenant_id, 'code' => $code, 'name' => $movement->product->name, 'serial' => $unit?->serial,
                'sku' => $origin?->sku, 'brand' => $origin?->brand, 'model' => $origin?->model, 'product_id' => $movement->product_id, 'stock_movement_id' => $movement->id,
                'branch_id' => $movement->branch_id, 'department_id' => $movement->department_id, 'employee_id' => $movement->employee_id, 'vehicle_id' => $movement->vehicle_id,
                'acquired_at' => $movement->date, 'cost' => round((float) $movement->total_cost / $quantity, 2),
            ]);
            $codes[] = $code;
        }

        return $codes;
    }

    /** OC elegida para recibir: lo pendiente con su costo de la orden, su proveedor y la factura si ya se registró */
    private function receiving(int $id): ?array
    {
        $r = Requisition::with(['items.product', 'supplier' => fn ($q) => $q->withTrashed()])->find($id);
        if (! $r?->isReceivable()) {
            return null;
        }
        $all = (float) $r->items->sum('quantity');

        return [
            'id' => $r->id, 'code' => $r->code(), 'order' => $r->purchase_order_number, 'supplier' => $r->supplier?->only(['id', 'name', 'ruc']),
            'invoice' => $r->invoice_number, 'invoice_date' => $r->invoice_date?->toDateString(),
            'currency' => $r->currency ?: 'PEN', 'exchange_rate' => $r->exchange_rate !== null ? (float) $r->exchange_rate : null,
            'branch_id' => Branch::where('name', $r->agency)->value('id'),
            'items' => $r->items->where('kind', 'product')->filter(fn ($i) => $i->quantity - $i->received_quantity > 0.0005)->map(fn ($i) => [
                'id' => $i->id, 'product' => $i->fullName(), 'unit' => $i->product?->unit, 'quantity' => round((float) $i->quantity - (float) $i->received_quantity, 3),
                'unit_cost' => round($i->subtotal !== null ? $i->subtotal / max((float) $i->quantity, 0.001) : ($all > 0 ? (float) $r->amount / $all : 0), 4),
            ])->values(),
        ];
    }
}
