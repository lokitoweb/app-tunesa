<?php

namespace App\Modules\Finance\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Services\AuditLogger;
use App\Modules\Finance\Models\Product;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\StockInvoice;
use App\Modules\Finance\Models\StockMovement;
use App\Modules\Finance\Models\StockUnit;
use App\Modules\Finance\Models\Supplier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ingreso al almacén (HAL-09 y HAL-12), en un solo formulario: factura de compra digitada, recepción de una OC
 * (con su factura o antes de que llegue) y saldo inicial o ajuste. Al guardar suma al stock y al kardex; aquí se
 * registran SKU, marca, modelo y series, y cada entrada conserva la orden y el requerimiento de origen.
 */
class StockEntryWebController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function store(Request $request): RedirectResponse
    {
        $tenant = current_tenant_id_or_null();
        abort_unless($tenant, 422, 'Elige una empresa.');
        $r = $request->filled('requisition_id') ? Requisition::with('items.product')->findOrFail($request->integer('requisition_id')) : null;
        abort_if($r && ! $r->isReceivable(), 422, 'Esa orden no está por recibir: revisa que esté emitida y que no se haya recibido completa.');

        $data = $this->validated($request, $tenant, $r);
        $rate = $data['currency'] === 'USD' ? (float) $data['exchange_rate'] : 1.0;

        [$entries, $invoice] = DB::transaction(function () use ($data, $r, $rate, $request, $tenant) {
            // La orden bloqueada: dos recepciones a la vez no pasan de lo pedido
            if ($r && ! Requisition::whereKey($r->id)->lockForUpdate()->first()?->isReceivable()) {
                throw ValidationException::withMessages(['items' => 'Esa orden ya se recibió. Actualiza la pantalla.']);
            }
            $invoice = $data['with_invoice'] ? $this->invoice($data, $r, $request, $tenant) : null;
            $entries = [];
            $total = 0;
            foreach ($data['items'] as $n => $line) {
                $qty = round((float) $line['quantity'], 3);
                if ($qty <= 0) {
                    continue;
                }
                $item = $r ? $r->items()->findOrFail($line['id']) : null;
                if ($item && $qty > ($pending = round((float) $item->quantity - (float) $item->received_quantity, 3)) + 0.0005) {
                    throw ValidationException::withMessages(["items.{$n}.quantity" => "Se recibe más de lo pedido (pendiente: {$pending})."]);
                }
                $productId = $item?->product_id ?? $this->product($line)->id;
                $movement = StockMovement::record([
                    'tenant_id' => $tenant, 'product_id' => $productId, 'branch_id' => $data['branch_id'], 'type' => 'in', 'date' => $data['date'],
                    'quantity' => $qty, 'unit_cost' => round((float) $line['unit_cost'] * $rate, 4), 'requisition_id' => $r?->id, 'requisition_item_id' => $item?->id,
                    'vehicle_id' => $r?->vehicle_id, 'reference' => $r?->purchase_order_number ?? $invoice?->document() ?? $data['reference'],
                    'stock_invoice_id' => $invoice?->id, 'user_id' => $request->user()->id,
                    ...array_map(fn ($k) => filled($line[$k] ?? null) ? trim($line[$k]) : null, ['sku' => 'sku', 'brand' => 'brand', 'model' => 'model']),
                ]);
                $this->units($movement, $line['serials'] ?? [], $n);
                $item?->increment('received_quantity', $qty);
                $total += $qty * (float) $line['unit_cost'];
                $entries[] = $movement;
            }
            if (! $entries) {
                throw ValidationException::withMessages(['items' => 'Indica la cantidad recibida de al menos un producto.']);
            }
            $invoice?->update(['total' => round((float) $invoice->total + $total, 2)]);

            if ($r) {
                $done = $r->items()->where('kind', 'product')->whereColumn('received_quantity', '<', 'quantity')->doesntExist();
                // La factura digitada aquí queda también en la orden, si aún no tenía (su PDF se adjunta desde ella)
                $r->update(($done ? ['received_at' => now()] : []) + ($invoice && blank($r->invoice_number)
                    ? ['invoice_number' => $invoice->document(), 'invoice_date' => $invoice->issued_at] : []));
            }

            return [$entries, $invoice];
        });

        $meta = ['lines' => count($entries)] + ($invoice ? ['invoice' => $invoice->document()] : []);
        $r ? $this->audit->log('requisition.received', $r, ['code' => $r->code(), 'order' => $r->purchase_order_number] + $meta)
            : $this->audit->log('stock.in', $entries[0], $meta);

        return redirect()->route('inventory.index', ['branch' => $data['branch_id']])->with('success', match (true) {
            ! $r            => $invoice ? "Factura {$invoice->document()} ingresada: el stock ya está actualizado." : 'Entrada registrada.',
            (bool) $r->received_at => 'Orden recibida completa en almacén.',
            default         => 'Recepción parcial registrada: lo demás sigue por recibir.',
        });
    }

    private function validated(Request $request, int $tenant, ?Requisition $r): array
    {
        $invoice = $request->boolean('with_invoice');

        return $request->validate([
            'with_invoice'  => ['required', 'boolean'],
            'branch_id'     => ['required', Rule::exists('branches', 'id')->where('tenant_id', $tenant)->whereNull('deleted_at')],
            'date'          => ['required', 'date', 'before_or_equal:today'],
            'currency'      => ['required', Rule::in(['PEN', 'USD'])],
            'exchange_rate' => ['nullable', 'required_if:currency,USD', 'numeric', 'min:0.0001', 'max:9999'],
            // Sin orden ni factura es saldo inicial o ajuste: se dice por qué
            'reference'     => ['nullable', Rule::requiredIf(! $invoice && ! $r), 'string', 'max:100'],
            'series'        => ['nullable', Rule::requiredIf($invoice), 'string', 'max:10', 'regex:/^[A-Za-z0-9]+$/'],
            'number'        => ['nullable', Rule::requiredIf($invoice), 'string', 'max:20', 'regex:/^\d*[1-9]\d*$/'],
            'issued_at'     => ['nullable', Rule::requiredIf($invoice), 'date', 'before_or_equal:today'],
            // Con orden, el proveedor es el suyo; sin orden, uno registrado o uno nuevo por su RUC
            'supplier_id'   => ['nullable', Rule::exists('suppliers', 'id')->where('tenant_id', $tenant)->whereNull('deleted_at')],
            'ruc'           => ['nullable', Rule::requiredIf($invoice && ! $r && ! $request->filled('supplier_id')), 'digits:11'],
            'supplier_name' => ['nullable', 'required_with:ruc', 'string', 'max:250'],
            'items'             => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id'        => $r ? ['required', 'integer', 'distinct', Rule::in($r->items->where('kind', 'product')->pluck('id')->all())] : ['nullable'],
            'items.*.product'   => [$r ? 'nullable' : 'required', 'string', 'max:100'],
            'items.*.unit'      => ['nullable', Rule::in(RequisitionWebController::options()['units'])],
            'items.*.quantity'  => ['required', 'numeric', $r ? 'min:0' : 'min:0.001', 'max:99999999'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'items.*.sku'       => ['nullable', 'string', 'max:60'],
            'items.*.brand'     => ['nullable', 'string', 'max:60'],
            'items.*.model'     => ['nullable', 'string', 'max:60'],
            'items.*.serials'   => ['nullable', 'array', 'max:500'],
            'items.*.serials.*' => ['required', 'string', 'max:100'],
        ], [
            'reference.required' => 'Indica el motivo: saldo inicial, ajuste de inventario…', 'series.regex' => 'La serie solo lleva letras y números (F001).',
            'number.regex' => 'El número de la factura solo lleva dígitos.', 'ruc.required' => 'Elige el proveedor o escribe el RUC de uno nuevo.',
            'exchange_rate.required_if' => 'Indica el tipo de cambio de la factura.',
        ], [
            'branch_id' => 'el almacén', 'date' => 'la fecha de ingreso', 'series' => 'la serie', 'number' => 'el número', 'issued_at' => 'la fecha de la factura',
            'supplier_id' => 'el proveedor', 'ruc' => 'el RUC', 'supplier_name' => 'la razón social', 'exchange_rate' => 'el tipo de cambio',
            'items.*.product' => 'el producto', 'items.*.quantity' => 'la cantidad', 'items.*.unit_cost' => 'el costo unitario', 'items.*.serials.*' => 'el número de serie',
        ]);
    }

    /**
     * La misma factura no entra dos veces: solo se repite en la misma orden, cuando su mercadería llega en partes
     * (ahí el tope es lo que falta recibir).
     */
    private function invoice(array $data, ?Requisition $r, Request $request, int $tenant): StockInvoice
    {
        $supplier = $r ? $r->supplier()->withTrashed()->first() : $this->supplier($data);
        if (! $supplier) {
            throw ValidationException::withMessages(['supplier_id' => 'Elige el proveedor de la factura.']);
        }
        $document = StockInvoice::normalize("{$data['series']}-{$data['number']}");
        [$series, $number] = explode('-', $document, 2);
        $key = ['tenant_id' => $tenant, 'supplier_id' => $supplier->id, 'series' => $series, 'number' => $number];

        // Digitada sin orden, pero es la factura de una OC: por ahí se recibe, para no sumar dos veces ni perder el origen
        $order = Requisition::where('supplier_id', $supplier->id)->whereNotNull('purchase_order_number')->whereNotNull('invoice_number')
            ->when($r, fn ($q) => $q->whereKeyNot($r->id))->get(['id', 'invoice_number', 'purchase_order_number'])
            ->first(fn (Requisition $x) => StockInvoice::normalize($x->invoice_number) === $document);
        if ($order) {
            throw ValidationException::withMessages(['number' => "Esa factura es de la orden {$order->purchase_order_number}: recíbela desde esa orden."]);
        }

        $invoice = StockInvoice::where($key)->lockForUpdate()->first();
        if ($invoice && (! $r || $invoice->requisition_id !== $r->id)) {
            throw ValidationException::withMessages(['number' => "La factura {$document} de {$supplier->name} ya se ingresó el {$invoice->created_at->timezone(tenant_timezone())->format('d/m/Y')}."]);
        }

        return $invoice ?? StockInvoice::create($key + ['requisition_id' => $r?->id, 'branch_id' => $data['branch_id'], 'issued_at' => $data['issued_at'],
            'currency' => $data['currency'], 'exchange_rate' => $data['currency'] === 'USD' ? $data['exchange_rate'] : null, 'user_id' => $request->user()->id]);
    }

    /** Proveedor elegido, o el de ese RUC (si se había eliminado, se reactiva; si no existe, se registra) */
    private function supplier(array $data): Supplier
    {
        if (! empty($data['supplier_id'])) {
            return Supplier::findOrFail($data['supplier_id']);
        }
        if ($supplier = Supplier::withTrashed()->where('ruc', $data['ruc'])->first()) {
            if ($supplier->trashed()) {
                $supplier->restore();
                $this->audit->log('supplier.restored', $supplier, ['name' => $supplier->name, 'ruc' => $supplier->ruc]);
            }

            return $supplier;
        }
        $supplier = Supplier::create(['ruc' => $data['ruc'], 'name' => trim($data['supplier_name']), 'is_active' => true]);
        $this->audit->log('supplier.created', $supplier, ['name' => $supplier->name, 'ruc' => $supplier->ruc]);

        return $supplier;
    }

    /** Producto del catálogo por su nombre (sin duplicarlo por mayúsculas); si es nuevo, se crea */
    private function product(array $line): Product
    {
        $name = trim($line['product']);

        return Product::whereRaw('lower(name) = ?', [mb_strtolower($name)])->first()
            ?? Product::create(['name' => $name, 'unit' => $line['unit'] ?? 'UNIDAD (BIENES)']);
    }

    private function units(StockMovement $movement, array $serials, int $n): void
    {
        $serials = array_map(fn ($s) => mb_strtoupper(trim($s)), $serials);
        if (! $serials) {
            return;
        }
        $fail = fn (string $message) => throw ValidationException::withMessages(["items.{$n}.serials" => $message]);
        if (count($serials) !== count(array_unique($serials))) {
            $fail('Hay una serie repetida.');
        }
        if (abs(count($serials) - (float) $movement->quantity) > 0.0005) {
            $fail('Escribe una serie por unidad: van ' . count($serials) . ' de ' . (float) $movement->quantity . '.');
        }
        if ($taken = StockUnit::inStock()->where('product_id', $movement->product_id)->whereIn('serial', $serials)->value('serial')) {
            $fail("La serie {$taken} ya está en almacén.");
        }
        foreach ($serials as $serial) {
            $movement->unitsIn()->create(['tenant_id' => $movement->tenant_id, 'product_id' => $movement->product_id, 'branch_id' => $movement->branch_id, 'serial' => $serial]);
        }
    }
}
