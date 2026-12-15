<?php

namespace App\Services\Reports;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams rows as a CSV download. Text cells that a spreadsheet would read
 * as a formula are prefixed with an apostrophe (CSV injection).
 */
class CsvExport
{
    /**
     * @param  list<string>  $headers
     * @param  iterable<array<int|string, mixed>>  $rows
     */
    public function download(string $filename, array $headers, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $this->write('php://output', $headers, $rows),
            $filename,
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /**
     * Write the rows to a file or stream (UTF-8 with a byte order mark, so
     * spreadsheet programs read Indian names correctly).
     *
     * @param  list<string>  $headers
     * @param  iterable<array<int|string, mixed>>  $rows
     */
    public function write(string $path, array $headers, iterable $rows): void
    {
        $output = fopen($path, 'w');
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, $headers, escape: '');

        foreach ($rows as $row) {
            fputcsv($output, array_map(self::cell(...), array_values($row)), escape: '');
        }

        fclose($output);
    }

    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
