<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Models\FuelLoad;
use App\Modules\Finance\Models\PettyCashExpense;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\StockInvoice;
use App\Modules\Finance\Models\StockMovement;
use App\Modules\Finance\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Centro de costo por vehículo (informe de pruebas Esolutionsnet, HAL-10): cuánto gastó cada placa en el periodo, con su
 * concepto. Reúne salidas de almacén, órdenes, combustible y caja chica, y cada gasto cuenta una sola vez:
 *  - lo que entra al almacén cuenta cuando sale hacia la placa, no en la orden ni en la factura con que se compró;
 *  - el mismo comprobante registrado en dos módulos cuenta en el más detallado: almacén, combustible, orden, caja chica.
 * Lo que se descuenta por esto queda en la lista con counted = false y su motivo.
 */
final class VehicleCosts
{
    /** @var array<string, list<array{ruc: ?string, currency: string, total: float, left: float, reason: string}>> comprobante => dónde ya cuenta */
    private array $claims = [];

    /** @var array<int, array<string, mixed>> */
    private array $lines = [];

    /** @var array<int, string> */
    private array $plates;

    /** @var array<string, string> placa sin guion ni espacios => como está en Vehículos */
    private array $names;

    /** @return Collection<int, array<string, mixed>> */
    public static function lines(string $from, string $to, ?string $plate = null): Collection
    {
        return (new self)->collect($from, $to, Vehicle::plateKey($plate));
    }

    private function collect(string $from, string $to, string $only): Collection
    {
        $this->plates = Vehicle::withTrashed()->pluck('plate', 'id')->all();
        $this->names = collect($this->plates)->mapWithKeys(fn ($p) => [Vehicle::plateKey($p) => $p])->all();
        $days = [$from, "{$to} 23:59:59"]; // SQLite guarda la fecha con hora
        $ids = $only === '' ? array_keys($this->plates) : array_keys(array_filter($this->plates, fn ($p) => Vehicle::plateKey($p) === $only));

        $exits = StockMovement::with(['product:id,name', 'branch:id,name'])->where('type', 'out')->whereIn('vehicle_id', $ids)->whereBetween('date', $days)->get();
        $loads = FuelLoad::with('supplier:id,name,ruc')->whereIn('vehicle_id', $ids)->whereBetween('date', $days)->orderBy('date')->get();
        $tz = tenant_timezone();
        $orders = $this->ordersWithPlate()->with(['supplier' => fn ($q) => $q->withTrashed()->select('id', 'name', 'ruc'), 'items.product:id,name'])
            ->whereBetween('ordered_at', [Carbon::parse($from, $tz)->startOfDay()->utc(), Carbon::parse($to, $tz)->endOfDay()->utc()])->orderBy('ordered_at')->get()
            ->filter(fn (Requisition $r) => $only === '' || Vehicle::plateKey($r->plate) === $only);
        $expenses = PettyCashExpense::counted()->where('movement', 'EGRESO')->whereIn('vehicle_id', $ids)->whereBetween('date', $days)->orderBy('date')->get();

        foreach ($exits as $m) {
            $this->add($m->vehicle_id, $m->date->toDateString(), $m->product?->name, implode(' · ', array_filter([self::number($m->quantity) . ' unid.', $m->branch?->name, $m->reference])),
                'Almacén', null, 'PEN', (float) $m->total_cost);
        }

        $this->claimInvoices($loads->pluck('document_number')->merge($expenses->pluck('document_number')));
        foreach ($loads as $l) {
            $this->addOnce($l->vehicle_id, $l->date->toDateString(), 'COMBUSTIBLE', implode(' · ', array_filter([$l->fuel_type, self::number($l->gallons) . ' gal.', $l->supplier?->name])),
                'Combustible', $l->document_number, 'PEN', (float) $l->total, $l->supplier?->ruc);
        }

        // Un comprobante puede haberse registrado en el otro módulo unas semanas antes o después
        $near = [Carbon::parse($from)->subMonths(3), Carbon::parse($to)->addMonths(3)];
        $this->claims = [];
        if ($orders->isNotEmpty() || $expenses->isNotEmpty()) {
            FuelLoad::with('supplier:id,ruc')->whereNotNull('document_number')->whereBetween('date', [$near[0]->toDateString(), $near[1]->toDateString()])->get()
                ->each(fn (FuelLoad $l) => $this->claim($l->document_number, $l->supplier?->ruc, 'PEN', (float) $l->total, 'Ya cuenta en Combustible'));
        }
        foreach ($orders as $r) {
            $this->addOrder($r, $r->ordered_at->timezone($tz)->toDateString());
        }

        $this->claimInvoices($expenses->pluck('document_number'));
        if ($expenses->isNotEmpty()) {
            $this->ordersWithPlate()->whereNotNull('invoice_number')->whereBetween('ordered_at', $near)->with(['supplier' => fn ($q) => $q->withTrashed()->select('id', 'ruc')])->get()
                ->each(fn (Requisition $r) => $this->claim($r->invoice_number, $r->supplier?->ruc, $r->currency ?: 'PEN', (float) $r->amount, "Ya cuenta en la orden {$r->orderNumber()}"));
        }
        foreach ($expenses as $e) {
            $this->addOnce($e->vehicle_id, $e->date->toDateString(), $e->category ?: $e->expense_type, implode(' · ', array_filter([$e->description, $e->beneficiary])),
                'Caja chica', $e->document_number, $e->currency, (float) $e->amount, $e->ruc);
        }

        return collect($this->lines)->sortBy([['plate', 'asc'], ['date', 'asc']])->values();
    }

    private function ordersWithPlate()
    {
        return Requisition::whereIn('stage', ['ordered', 'paid'])->whereNotNull('plate')->where('plate', '!=', '');
    }

    /** Cada ítem de la orden con su parte del monto; lo recibido en almacén no cuenta aquí, cuenta al salir */
    private function addOrder(Requisition $r, string $date): void
    {
        $key = Vehicle::plateKey($r->plate);
        $plate = $this->names[$key] ?? mb_strtoupper(trim($r->plate));
        $add = fn (?string $concept, float $amount, ?string $reason = null) => $this->push($plate, $date, $concept, implode(' · ', array_filter([$r->detail, $r->supplier?->name])),
            'Requerimiento', $r->orderNumber(), $r->currency ?: 'PEN', $amount, $reason, $r->id);
        $amount = (float) $r->amount;
        $priced = $r->items->every(fn ($i) => $i->subtotal !== null) && (float) $r->items->sum('subtotal') > 0;
        $weight = fn ($i) => (float) ($priced ? $i->subtotal : $i->quantity);
        $weights = (float) $r->items->sum($weight);
        $parts = [];
        $left = $amount;
        foreach ($r->items as $n => $item) {
            $share = $n === $r->items->count() - 1 ? $left : ($weights > 0 ? round($amount * $weight($item) / $weights, 2) : 0.0);
            $left = round($left - $share, 2);
            $received = $item->kind === 'product' && (float) $item->quantity > 0 ? round($share * min(1, (float) $item->received_quantity / (float) $item->quantity), 2) : 0.0;
            if ($received > 0) {
                $add($item->fullName(), $received, 'Entró al almacén: cuenta cuando sale hacia la placa');
            }
            $parts[] = [$item->fullName(), round($share - $received, 2)];
        }
        foreach ($parts ?: [[$r->classification ?: $r->detail, $amount]] as [$concept, $part]) {
            [$covered, $reason] = $this->covered($r->invoice_number, $r->supplier?->ruc, $r->currency ?: 'PEN', $part);
            if ($covered > 0) {
                $add($concept, $covered, $reason);
            }
            if ($part - $covered > 0.004) {
                $add($concept, round($part - $covered, 2));
            }
        }
    }

    private function addOnce(int $vehicle, string $date, ?string $concept, string $detail, string $source, ?string $document, string $currency, float $amount, ?string $ruc): void
    {
        [$covered, $reason] = $this->covered($document, $ruc, $currency, $amount);
        if ($covered > 0) {
            $this->add($vehicle, $date, $concept, $detail, $source, $document, $currency, $covered, $reason);
        }
        if ($amount - $covered > 0.004) {
            $this->add($vehicle, $date, $concept, $detail, $source, $document, $currency, round($amount - $covered, 2));
        }
    }

    private function add(int $vehicle, string $date, ?string $concept, string $detail, string $source, ?string $document, string $currency, float $amount, ?string $reason = null): void
    {
        $this->push($this->plates[$vehicle], $date, $concept, $detail, $source, $document, $currency, $amount, $reason);
    }

    private function push(string $plate, string $date, ?string $concept, string $detail, string $source, ?string $document, string $currency, float $amount, ?string $reason, ?int $requisition = null): void
    {
        $this->lines[] = ['plate' => $plate, 'date' => $date, 'concept' => mb_strtoupper(trim((string) $concept)) ?: 'SIN CONCEPTO', 'detail' => $detail, 'source' => $source, 'document' => $document,
            'currency' => $currency, 'amount' => round($amount, 2), 'counted' => $reason === null, 'reason' => $reason, 'requisition_id' => $requisition];
    }

    /** Facturas ingresadas al almacén con esos números */
    private function claimInvoices(Collection $documents): void
    {
        $numbers = $documents->filter()->map(fn ($d) => explode('-', StockInvoice::normalize($d), 2)[1])->filter()->unique();
        if ($numbers->isNotEmpty()) {
            StockInvoice::with('supplier:id,ruc')->whereIn('number', $numbers)->get()
                ->each(fn (StockInvoice $i) => $this->claim($i->document(), $i->supplier?->ruc, $i->currency, (float) $i->total, 'Entró al almacén: cuenta cuando sale hacia la placa'));
        }
    }

    private function claim(string $document, ?string $ruc, string $currency, float $total, string $reason): void
    {
        $this->claims[StockInvoice::normalize($document)][] = ['ruc' => $ruc, 'currency' => $currency, 'total' => $total, 'left' => $total, 'reason' => $reason];
    }

    /**
     * Parte del monto que ya cuenta en otro módulo con el mismo comprobante. Sin el RUC de uno de los dos, el número
     * no basta (F001-77 lo tienen muchos emisores): debe coincidir también el monto.
     *
     * @return array{0: float, 1: ?string}
     */
    private function covered(?string $document, ?string $ruc, string $currency, float $amount): array
    {
        $key = StockInvoice::normalize((string) $document);
        if (! preg_match('/\d/', $key)) {
            return [0.0, null];
        }
        $covered = 0.0;
        $reason = null;
        foreach ($this->claims[$key] ?? [] as $i => $c) {
            $same = $c['ruc'] && $ruc ? $c['ruc'] === $ruc : abs($c['total'] - $amount) < 0.01;
            $part = $same && $c['currency'] === $currency ? min($c['left'], round($amount - $covered, 2)) : 0;
            if ($part > 0) {
                $this->claims[$key][$i]['left'] = round($c['left'] - $part, 2);
                $covered = round($covered + $part, 2);
                $reason ??= $c['reason'];
            }
        }

        return [$covered, $reason];
    }

    private static function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }
}
