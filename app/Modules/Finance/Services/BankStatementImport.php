<?php

namespace App\Modules\Finance\Services;

use App\Modules\Core\Support\SpreadsheetRows;
use Illuminate\Support\Str;

/**
 * Lee el extracto tal como lo descarga cada banco (Excel o CSV): busca la fila de encabezados aunque antes venga el
 * título y el número de cuenta, y acepta una columna de monto con signo o columnas separadas de cargo y abono.
 */
final class BankStatementImport
{
    public const MAX_ROWS = 5000;

    /**
     * @return array{rows: list<array{date: string, description: ?string, operation_number: ?string, amount: float}>, skipped: list<int>}|null
     *         null: no se encontraron las columnas de fecha y monto. skipped: filas con datos que no se pudieron leer
     */
    public static function read(string $path): ?array
    {
        $map = null;
        [$rows, $skipped] = [[], []];
        foreach (SpreadsheetRows::grid($path) as $i => $cells) {
            if ($map === null) {
                $found = self::columns($cells);
                if (isset($found['date']) && (isset($found['amount']) || isset($found['debit']) || isset($found['credit']))) {
                    $map = $found;
                }
                continue;
            }
            $cell = fn (string $field) => isset($map[$field]) ? ($cells[$map[$field]] ?? null) : null;
            $rawDate = $cell('date');
            $date = PettyCashImport::date(is_string($rawDate) ? substr(trim($rawDate), 0, 10) : $rawDate);
            $amount = isset($map['amount']) ? self::amount($cell('amount'))
                : round(abs(self::amount($cell('credit')) ?? 0) - abs(self::amount($cell('debit')) ?? 0), 2);
            if (! $date || ! $amount) {
                // Totales, saldos y pie de página no llevan fecha; con fecha pero sin monto legible sí se avisa
                if ($date) {
                    $skipped[] = $i + 1;
                }
                continue;
            }
            $text = fn (string $field, int $max) => Str::limit(trim(preg_replace('/\s+/u', ' ', (string) $cell($field))), $max, '') ?: null;
            $rows[] = ['date' => $date, 'description' => $text('description', 255), 'operation_number' => $text('operation_number', 60), 'amount' => $amount];
        }

        return $map === null ? null : ['rows' => $rows, 'skipped' => $skipped];
    }

    /** Encabezados de los bancos («Nro. de Operación», «F. Operación», «Cargo», «Importe»…) => índice de columna */
    private static function columns(array $header): array
    {
        $map = [];
        foreach ($header as $index => $title) {
            $k = preg_replace('/[^a-z]/', '', Str::lower(Str::ascii((string) $title)));
            $has = fn (string ...$words) => Str::contains($k, $words);
            $debit = $has('cargo', 'debito', 'retiro', 'egreso');
            $credit = $has('abono', 'credito', 'deposito', 'ingreso');
            $field = match (true) {
                $k === '' || $has('saldo', 'hora', 'usuario', 'sucursal', 'agencia', 'valuta', 'fechavalor', 'proceso') => null,
                $has('fecha') || Str::startsWith($k, 'foper')                => 'date',
                $has('descrip', 'concepto', 'glosa', 'detalle')              => 'description',
                $has('monto', 'importe') || ($debit && $credit)              => 'amount',
                $debit                                                       => 'debit',
                $credit                                                      => 'credit',
                $has('operac', 'referencia', 'nrodoc', 'nodoc', 'ndoc', 'numdoc', 'documento') => 'operation_number',
                default                                                      => null,
            };
            if ($field && ! isset($map[$field])) {
                $map[$field] = $index;
            }
        }

        return $map;
    }

    /** «S/ -1,200.50», «(1,200.50)», «1.200,50», «1,200.50-» o número de Excel; null si no es un monto */
    public static function amount(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return round((float) $value, 2);
        }
        $text = preg_replace('/[^\d.,()\-]/u', '', preg_replace('/^\s*(S\/\.?|US\$|USD|PEN|\$)/iu', '', trim((string) $value)));
        $negative = Str::contains($text, ['-', '(']);
        $digits = trim($text, '-()');
        if (preg_match('/,\d{1,2}$/', $digits)) { // coma decimal
            $digits = str_replace(['.', ','], ['', '.'], $digits);
        }
        $digits = str_replace(',', '', $digits);

        return is_numeric($digits) ? round(((float) $digits) * ($negative ? -1 : 1), 2) : null;
    }
}
