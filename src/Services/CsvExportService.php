<?php

namespace WildFoundry\CodeWeaver\Services;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CsvExportService — synchronous CSV export (CCT §10).
 *
 * - BOM UTF-8 so Excel detects the encoding;
 * - formula neutralization (=, +, -, @, tab, CR) on non-numeric strings;
 * - chunked reads, capped at MAX_ROWS per export;
 * - files are streamed to the client, never written to public/.
 */
class CsvExportService
{
    public const MAX_ROWS = 1000;

    public const CHUNK_SIZE = 500;

    public function streamDownload($query, string $filename, array $columns, string $delimiter = ','): StreamedResponse
    {
        $headers = array_values($columns);

        return response()->streamDownload(function () use ($query, $columns, $headers, $delimiter) {
            echo "\xEF\xBB\xBF";
            echo $this->csvLine($headers, $delimiter);

            $query
                ->orderBy('id')
                ->limit(self::MAX_ROWS)
                ->chunk(self::CHUNK_SIZE, function ($rows) use ($columns, $delimiter) {
                    foreach ($rows as $row) {
                        $values = array_map(fn ($column) => $row->{$column} ?? '', array_keys($columns));
                        echo $this->csvLine($values, $delimiter);
                    }
                });
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Build the CSV content for a set of records (used by tests and small exports).
     *
     * @param  iterable $rows    Records (models or stdClasses).
     * @param  array    $columns Map of record attribute → header label.
     */
    public function toCsv(iterable $rows, array $columns, string $delimiter = ','): string
    {
        $csv = "\xEF\xBB\xBF" . $this->csvLine(array_values($columns), $delimiter);

        foreach ($rows as $row) {
            $values = array_map(function ($column) use ($row) {
                $value = is_array($row) ? ($row[$column] ?? '') : ($row->{$column} ?? '');

                return $value;
            }, array_keys($columns));

            $csv .= $this->csvLine($values, $delimiter);
        }

        return $csv;
    }

    private function csvLine(array $values, string $delimiter): string
    {
        $cells = array_map(fn ($value) => $this->encodeCell($value, $delimiter), $values);

        return implode($delimiter, $cells) . "\r\n";
    }

    private function encodeCell(mixed $value, string $delimiter): string
    {
        $value = match (true) {
            $value === null  => '',
            is_bool($value)  => $value ? '1' : '0',
            default          => (string) $value,
        };

        $value = $this->neutralizeFormula($value);

        return '"' . str_replace('"', '""', $value) . '"';
    }

    /**
     * Spreadsheet formula injection guard (CCT §10): a cell that could be
     * interpreted as a formula is prefixed with a single quote. A leading
     * '+' is always dangerous (phone numbers, "+1" formulas) and a leading
     * '-' is only preserved for typed numeric values ("-12.5").
     */
    private function neutralizeFormula(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        $first = mb_substr($value, 0, 1);

        $dangerous = in_array($first, ['=', '+', '@'], true)
            || $first === "\t"
            || $first === "\r"
            || ($first === '-' && ! is_numeric($value));

        return $dangerous ? "'" . $value : $value;
    }
}
