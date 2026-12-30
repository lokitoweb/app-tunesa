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

    /**
     * Exportación de cuotas del ERP de escritorio (Frmcostos): una fila por cuota, con su número, banco, cuenta y
     * detracción. Se reconoce porque trae la columna «cuota» (número de cuota) y no «Número de cuotas». El orden
     * importa: «monto detracción» y «% detracción» se reconocen antes que «monto» y «detracción».
     */
    public const INSTALLMENT_COLUMNS = [
        'Empresa'           => ['company', ['empresa']],
        'Clasificación'     => ['classification', ['clasif']],
        'Proveedor'         => ['supplier_name', ['proveedor']],
        'RUC'               => ['ruc', ['ruc']],
        'Banco'             => ['bank', ['banco']],
        'Cuenta'            => ['account_number', ['cuenta']],
        'Glosa'             => ['detail', ['glosa', 'descrip', 'detalle']],
        'Fecha'             => ['date', ['fecha', 'vencimiento']],
        'Monto detracción'  => ['detraction_amount', ['monto detrac', 'importe detrac']],
        '% detracción'      => ['detraction_percent', ['% detrac', 'porcentaje']],
        'Detracción'        => ['detraction_number', ['detrac']],
        'Monto'             => ['amount', ['monto', 'importe']],
        'Moneda'            => ['currency', ['moneda']],
        'Cuota'             => ['installment', ['cuota']],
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
        $grid = SpreadsheetRows::grid($path);
        if (self::isInstallmentLayout($grid[0] ?? [])) {
            return self::checkInstallments($grid, $tenant, $companies);
        }
        $rows = array_filter(SpreadsheetRows::rows($grid, self::COLUMNS), fn ($r) => ! Str::startsWith(Str::upper((string) ($r['detail'] ?? '')), self::EXAMPLE));
        $branches = Branch::get(['id', 'name', 'code']);
        $suppliers = Supplier::withTrashed()->get(['id', 'name', 'ruc', 'deleted_at']);
        $key = fn (mixed $v) => PettyCashImport::key((string) $v);
        $errors = [];
        $others = 0;
        $out = [];
        foreach ($rows as $line => $row) {
            // El mismo archivo sirve para todas las empresas: aquí se toman solo las filas de la empresa abierta
            $company = $key($row['company'] ?? '');
            $match = self::companies($row['company'] ?? '', $companies);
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

    /** ¿El encabezado es el de la exportación de cuotas del ERP (columna «cuota», sin «Número de cuotas» ni «Fecha de inicio»)? */
    public static function isInstallmentLayout(array $header): bool
    {
        $titles = array_map(fn ($t) => Str::lower(Str::ascii(trim((string) $t))), $header);
        $installment = array_filter($titles, fn ($t) => Str::contains($t, 'cuota') && ! Str::contains($t, ['cuotas', 'monto', 'importe']));

        return $installment && ! array_filter($titles, fn ($t) => Str::contains($t, ['cuotas', 'inicio']));
    }

    /**
     * Empresas a las que se refiere el texto de la columna Empresa: por RUC o razón social; si no es exacta, la razón social
     * sin la forma societaria («TUNESA EXPRES S.A.C.» = «Tunesa Expres SAC») o contenida en la otra, solo si es una sola.
     *
     * @param  Collection<int, Tenant>  $companies
     * @return Collection<int, Tenant>
     */
    public static function companies(mixed $value, Collection $companies): Collection
    {
        $key = fn (mixed $v) => PettyCashImport::key((string) $v);
        $bare = fn (string $k) => trim(preg_replace('/(\s+(S\s*A\s*C|S\s*A\s*A|S\s*A|S\s*R\s*L|E\s*I\s*R\s*L|SOCIEDAD ANONIMA( CERRADA)?))+$/', '', $k));
        $company = $key($value);
        if ($company === '') {
            return collect();
        }
        $exact = $companies->filter(fn (Tenant $t) => $company === $key($t->ruc) || $company === $key($t->company_name));
        if ($exact->isNotEmpty()) {
            return $exact;
        }
        $name = $bare($company);
        foreach ([
            fn (string $other) => $name === $other,
            fn (string $other) => mb_strlen($name) >= 5 && mb_strlen($other) >= 5 && (Str::contains($other, $name) || Str::contains($name, $other)),
        ] as $test) {
            $found = $companies->filter(fn (Tenant $t) => $name !== '' && $test($bare($key($t->company_name))));
            if ($found->count() === 1) {
                return $found->values();
            }
        }

        return collect();
    }

    /**
     * Filas de la exportación de cuotas del ERP: cada fila es una cuota ya calculada (fecha, monto y número de cuota). Las
     * cuotas del mismo costo (clasificación, proveedor, glosa y moneda) van en un solo lote al importar.
     *
     * @param  array<int, array<int, mixed>>  $grid
     * @param  Collection<int, Tenant>  $companies
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>, 2: int}
     */
    private static function checkInstallments(array $grid, Tenant $tenant, Collection $companies): array
    {
        $suppliers = Supplier::withTrashed()->get(['id', 'name', 'ruc', 'deleted_at']);
        $key = fn (mixed $v) => PettyCashImport::key((string) $v);
        // El ERP exporta NULL en las celdas vacías
        $text = fn (mixed $v) => ($v = trim((string) $v)) === '' || Str::upper($v) === 'NULL' ? null : $v;
        // El ERP guarda cuotas calculadas con 4 decimales (15417.0982) y Excel agrega ruido (17376.740000000002): el módulo
        // guarda céntimos, así que se redondea a 2 decimales
        $money = function (mixed $v) use ($text) {
            $v = PettyCashImport::amount($text($v));

            return is_numeric($v) ? round((float) $v, 2) : $v;
        };
        $errors = [];
        $others = 0;
        $out = [];
        foreach (SpreadsheetRows::rows($grid, self::INSTALLMENT_COLUMNS) as $line => $row) {
            $company = $key($row['company'] ?? '');
            $match = self::companies($row['company'] ?? '', $companies);
            if ($match->isNotEmpty() && ! $match->contains('id', $tenant->id)) {
                $others++;
                continue;
            }
            $ruc = preg_replace('/\D/', '', (string) $text($row['ruc'] ?? ''));
            $name = trim((string) $text($row['supplier_name'] ?? ''));
            $supplier = $ruc !== '' ? $suppliers->firstWhere('ruc', $ruc) : $suppliers->whereNull('deleted_at')->first(fn ($s) => $name !== '' && $key($s->name) === $key($name));
            // Fecha con hora («2027-01-21 13:54:36»): vale el día
            $date = $text($row['date'] ?? null);
            $date = is_string($date) && preg_match('/^(\S+)\s+\d{1,2}:\d{2}(:\d{2})?$/', $date, $m) ? $m[1] : $date;
            $detraction = $money($row['detraction_amount'] ?? null);
            $percent = $text($row['detraction_percent'] ?? null);
            $number = $text($row['detraction_number'] ?? null);
            $data = [
                'classification'     => FixedCost::classification($text($row['classification'] ?? null)),
                'detail'             => trim((string) $text($row['detail'] ?? '')),
                'supplier_id'        => $supplier && ! $supplier->deleted_at ? $supplier->id : null,
                'supplier_name'      => $supplier?->name ?? $name,
                'ruc'                => $ruc ?: null,
                'branch_id'          => null,
                'bank'               => $text($row['bank'] ?? null),
                'account_number'     => $text($row['account_number'] ?? null),
                'amount'             => $money($row['amount'] ?? null),
                'currency'           => self::currency($row['currency'] ?? null),
                'date'               => PettyCashImport::date($date),
                'installment'        => is_numeric($row['installment'] ?? null) && (float) $row['installment'] == (int) $row['installment'] ? (int) $row['installment'] : ($row['installment'] ?? null),
                // Detracción en 0 es «sin detracción»
                'detraction_amount'  => is_numeric($detraction) && (float) $detraction == 0.0 ? null : $detraction,
                'detraction_percent' => is_numeric($percent) && (float) $percent == 0.0 ? null : $percent,
                'detraction_number'  => in_array($number, ['0', '-'], true) ? null : $number,
                'installments'       => 1,
            ];
            $validator = Validator::make($data, [
                'classification'     => ['required'],
                'detail'             => ['required', 'string', 'max:250'],
                'supplier_name'      => ['required', 'string', 'max:250'],
                'ruc'                => ['nullable', 'digits:11'],
                'bank'               => ['nullable', 'string', 'max:50'],
                'account_number'     => ['nullable', 'string', 'max:100'],
                'amount'             => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999'],
                'currency'           => ['required', Rule::in(array_keys(Requisition::CURRENCIES))],
                'date'               => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
                'installment'        => ['required', 'integer', 'between:1,999'],
                'detraction_amount'  => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
                'detraction_percent' => ['nullable', 'integer', 'between:0,100'],
                'detraction_number'  => ['nullable', 'string', 'max:50'],
            ], [
                'classification.required' => 'la clasificación debe ser ' . implode(', ', FixedCost::CLASSIFICATIONS) . '.',
                'date.date_format'        => 'la fecha no es válida (día/mes/año).',
                'currency.in'             => 'la moneda debe ser ' . implode(', ', array_keys(Requisition::CURRENCIES)) . '.',
            ], ['detail' => 'la glosa', 'supplier_name' => 'el proveedor', 'ruc' => 'el RUC', 'bank' => 'el banco', 'account_number' => 'la cuenta',
                'amount' => 'el monto', 'currency' => 'la moneda', 'date' => 'la fecha', 'installment' => 'el número de cuota',
                'detraction_amount' => 'el monto de detracción', 'detraction_percent' => 'el % de detracción', 'detraction_number' => 'la detracción']);
            $error = match (true) {
                $company !== '' && $match->isEmpty() => "la empresa «{$row['company']}» no está entre tus empresas.",
                $validator->fails()                  => $validator->errors()->first(),
                default                              => null,
            };
            $data['group'] = implode('|', array_map($key, [$data['classification'], $data['supplier_name'], $data['detail'], $data['currency']]));
            $data['dates'] = $error ? [] : [$data['date']];
            if ($error) {
                $errors[$line] = "Fila {$line}: {$error}";
            }
            $out[$line] = $data;
        }

        return [$out, $errors + self::repeatedInstallments($out, $errors), $others];
    }

    /**
     * La misma cuota (costo y número de cuota) no entra otra vez en un mes en que ya está registrada sin anular: así el
     * mismo archivo nunca se importa dos veces. Las filas repetidas dentro del archivo sí entran tal cual vienen del ERP.
     *
     * @return array<int, string>
     */
    private static function repeatedInstallments(array $rows, array $errors): array
    {
        $key = fn ($classification, $supplier, $detail, $installment) => implode('|', array_map(fn ($v) => PettyCashImport::key((string) $v), [$classification, $supplier, $detail, $installment]));
        $dates = array_merge(...array_values(array_column($rows, 'dates')) ?: [[]]);
        $taken = [];
        if ($dates) {
            FixedCost::where('is_active', true)->whereBetween('date', [Carbon::parse(min($dates))->startOfMonth()->toDateString(), Carbon::parse(max($dates))->endOfMonth()->toDateTimeString()])
                ->toBase()->get(['classification', 'supplier_name', 'detail', 'installment', 'date'])
                ->each(function ($c) use (&$taken, $key) {
                    $taken[$key($c->classification, $c->supplier_name, $c->detail, $c->installment)][substr($c->date, 0, 7)] = null;
                });
        }
        $found = [];
        foreach ($rows as $line => $row) {
            if (isset($errors[$line])) {
                continue;
            }
            $k = $key($row['classification'], $row['supplier_name'], $row['detail'], $row['installment']);
            $month = substr($row['date'], 0, 7);
            if (array_key_exists($month, $taken[$k] ?? [])) {
                $found[$line] = "Fila {$line}: la cuota {$row['installment']} de «{$row['detail']}» de {$row['supplier_name']} ya está registrada en "
                    . implode('/', array_reverse(explode('-', $month))) . '.';
            }
        }

        return $found;
    }

    /**
     * Lotes de la exportación de cuotas, en el orden del archivo: las cuotas del mismo costo van juntas y empieza otro lote
     * cuando un número de cuota se repite (dos préstamos con la misma glosa, o una fila repetida).
     *
     * @return list<list<array<string, mixed>>>
     */
    public static function batches(array $rows): array
    {
        $batches = [];
        $open = [];
        foreach ($rows as $row) {
            $i = $open[$row['group']] ?? null;
            if ($i === null || in_array($row['installment'], array_column($batches[$i], 'installment'), true)) {
                $i = $open[$row['group']] = count($batches);
                $batches[$i] = [];
            }
            $batches[$i][] = $row;
        }

        return $batches;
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
