<?php

namespace App\Modules\Finance\Services;

use App\Modules\Core\Models\Branch;
use App\Modules\Core\Models\Tenant;
use App\Modules\Core\Support\SpreadsheetRows;
use App\Modules\Finance\Models\FixedCost;
use App\Modules\Finance\Models\Requisition;
use App\Modules\Finance\Models\Supplier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Plantilla e importación de costos fijos (informe de pruebas Esolutionsnet, HAL-08): cada fila genera sus cuotas mensuales */
final class FixedCostImport
{
    public const MAX_ROWS = 500;

    /** Encabezado de la plantilla => campo (se reconoce por palabra clave, sin tildes) */
    public const COLUMNS = [
        'Empresa'             => ['company', ['empresa']],
        'Agencia'             => ['branch', ['agencia', 'sede']],
        'Clasificación'       => ['classification', ['clasif']],
        'Descripción'         => ['detail', ['descrip', 'detalle']],
        'Proveedor'           => ['supplier_name', ['proveedor']],
        'RUC'                 => ['ruc', ['ruc']],
        'Monto por cuota'     => ['amount', ['monto', 'importe']],
        'Moneda'              => ['currency', ['moneda']],
        'Día de vencimiento'  => ['due_day', ['vencimiento', 'dia']],
        'Fecha de inicio'     => ['start', ['inicio', 'fecha']],
        'Número de cuotas'    => ['installments', ['cuotas']],
    ];

    /** La fila de ejemplo de la plantilla no se importa aunque se quede en el archivo */
    private const EXAMPLE = 'EJEMPLO';

    public static function template(string $path, Tenant $tenant): void
    {
        SpreadsheetRows::template($path, 'Costos fijos', self::COLUMNS, [$tenant->company_name, (string) Branch::orderBy('name')->value('name'), 'ARRENDAMIENTO',
            self::EXAMPLE . ': alquiler de oficina (borra esta fila)', 'Inmobiliaria Norte SAC', '20123456789', 1500.00, 'PEN', 5, now()->addYear()->startOfYear()->format('d/m/Y'), 12]);
    }

    /**
     * Filas del archivo listas para generar sus cuotas, el error de cada fila y cuántas son de otra empresa.
     *
     * @param  Collection<int, Tenant>  $companies  empresas a las que tiene acceso quien importa
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>, 2: int}
     */
    public static function check(string $path, Tenant $tenant, Collection $companies): array
    {
        $rows = array_filter(SpreadsheetRows::read($path, self::COLUMNS), fn ($r) => ! Str::startsWith(Str::upper((string) ($r['detail'] ?? '')), self::EXAMPLE));
        $branches = Branch::get(['id', 'name', 'code']);
        $suppliers = Supplier::withTrashed()->get(['id', 'name', 'ruc', 'deleted_at']);
        $key = fn (mixed $v) => PettyCashImport::key((string) $v);
        $errors = [];
        $others = 0;
        $out = [];
        foreach ($rows as $line => $row) {
            // El mismo archivo sirve para todas las empresas: aquí se toman solo las filas de la empresa abierta
            $company = $key($row['company'] ?? '');
            $match = $companies->filter(fn (Tenant $t) => $company !== '' && ($company === $key($t->ruc) || $company === $key($t->company_name)));
            if ($match->isNotEmpty() && ! $match->contains('id', $tenant->id)) {
                $others++;
                continue;
            }
            $ruc = preg_replace('/\D/', '', (string) ($row['ruc'] ?? ''));
            $name = trim((string) ($row['supplier_name'] ?? ''));
            $supplier = $ruc !== '' ? $suppliers->firstWhere('ruc', $ruc) : $suppliers->whereNull('deleted_at')->first(fn ($s) => $name !== '' && $key($s->name) === $key($name));
            $branch = $key($row['branch'] ?? '');
            $data = [
                'classification' => FixedCost::classification($row['classification'] ?? null),
                'detail'         => trim((string) ($row['detail'] ?? '')),
                'supplier_id'    => $supplier && ! $supplier->deleted_at ? $supplier->id : null,
                'supplier_name'  => $supplier?->name ?? $name,
                'ruc'            => $ruc ?: null,
                'branch_id'      => $branch === '' ? null : $branches->first(fn ($b) => in_array($branch, [$key($b->name), $key($b->code)], true))?->id,
                'amount'         => PettyCashImport::amount($row['amount'] ?? null),
                'currency'       => self::currency($row['currency'] ?? null),
                'start'          => PettyCashImport::date($row['start'] ?? null),
                'due_day'        => $row['due_day'] ?? null,
                'installments'   => $row['installments'] ?? null,
            ];
            $validator = Validator::make($data, [
                'classification' => ['required'],
                'detail'         => ['required', 'string', 'max:250'],
                'supplier_name'  => ['required', 'string', 'max:250'],
                'ruc'            => ['nullable', 'digits:11'],
                'amount'         => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999'],
                'currency'       => ['required', Rule::in(array_keys(Requisition::CURRENCIES))],
                'start'          => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
                'due_day'        => ['nullable', 'integer', 'between:1,31'],
                'installments'   => ['required', 'integer', 'between:1,60'],
            ], [
                'classification.required' => 'la clasificación debe ser ' . implode(', ', FixedCost::CLASSIFICATIONS) . '.',
                'start.date_format'       => 'la fecha de inicio no es válida (día/mes/año).',
                'currency.in'             => 'la moneda debe ser ' . implode(', ', array_keys(Requisition::CURRENCIES)) . '.',
            ], ['detail' => 'la descripción', 'supplier_name' => 'el proveedor', 'ruc' => 'el RUC', 'amount' => 'el monto por cuota', 'currency' => 'la moneda',
                'start' => 'la fecha de inicio', 'due_day' => 'el día de vencimiento', 'installments' => 'el número de cuotas']);
            $error = match (true) {
                $company !== '' && $match->isEmpty()  => "la empresa «{$row['company']}» no está entre tus empresas.",
                $branch !== '' && ! $data['branch_id'] => "la agencia «{$row['branch']}» no existe en esta empresa.",
                $validator->fails()                   => $validator->errors()->first(),
                default                               => null,
            };
            if ($error) {
                $errors[$line] = "Fila {$line}: {$error}";
                $out[$line] = $data + ['dates' => []];
                continue;
            }
            // La primera cuota vence el día indicado, desde la fecha de inicio (si ese día ya pasó, el mes siguiente)
            $start = Carbon::parse($data['start']);
            $day = (int) ($data['due_day'] ?: $start->day);
            $month = $start->copy()->startOfMonth();
            if (min($day, $month->daysInMonth) < $start->day) {
                $month->addMonth();
            }
            $data['due_day'] = $day;
            $data['date'] = $month->copy()->day(min($day, $month->daysInMonth))->toDateString();
            $data['dates'] = FixedCost::dueDates($data['date'], (int) $data['installments'], $day);
            $out[$line] = $data;
        }

        return [$out, $errors + self::duplicates($out, $errors), $others];
    }

    /**
     * El mismo costo (clasificación, proveedor y descripción) no se repite en un mes de la misma agencia, ni en el archivo
     * ni con lo ya registrado sin anular.
     *
     * @return array<int, string>
     */
    private static function duplicates(array $rows, array $errors): array
    {
        $key = fn ($classification, $supplier, $detail) => implode('|', array_map(PettyCashImport::key(...), [$classification, $supplier, $detail]));
        $dates = array_merge(...array_values(array_column($rows, 'dates')) ?: [[]]);
        $taken = [];
        if ($dates) {
            FixedCost::where('is_active', true)->whereBetween('date', [Carbon::parse(min($dates))->startOfMonth()->toDateString(), Carbon::parse(max($dates))->endOfMonth()->toDateTimeString()])
                ->toBase()->get(['classification', 'supplier_name', 'detail', 'date', 'branch_id'])
                ->each(function ($c) use (&$taken, $key) {
                    $taken[$key($c->classification, $c->supplier_name, $c->detail)][substr($c->date, 0, 7)][] = [$c->branch_id, null];
                });
        }
        $found = [];
        foreach ($rows as $line => $row) {
            if (isset($errors[$line])) {
                continue;
            }
            $k = $key($row['classification'], $row['supplier_name'], $row['detail']);
            foreach ($row['dates'] as $date) {
                $month = substr($date, 0, 7);
                foreach ($taken[$k][$month] ?? [] as [$branch, $other]) {
                    // Sin agencia en uno de los dos no se puede saber que son distintos
                    if (! $branch || ! $row['branch_id'] || (int) $branch === $row['branch_id']) {
                        $found[$line] = "Fila {$line}: «{$row['detail']}» de {$row['supplier_name']} " . ($other ? "se repite en la fila {$other}" : 'ya está registrado') . ' en ' . implode('/', array_reverse(explode('-', $month))) . '.';
                        continue 3;
                    }
                }
            }
            foreach ($row['dates'] as $date) {
                $taken[$k][substr($date, 0, 7)][] = [$row['branch_id'], $line];
            }
        }

        return $found;
    }

    private static function currency(mixed $value): string
    {
        $v = Str::upper(Str::ascii(trim((string) $value)));

        return match (true) {
            in_array($v, ['', 'S/', 'S/.', 'SOL', 'SOLES'], true) => 'PEN',
            in_array($v, ['$', 'US$', 'DOLAR', 'DOLARES'], true)  => 'USD',
            in_array($v, ['EURO', 'EUROS'], true)                 => 'EUR',
            default                                               => $v,
        };
    }
}
