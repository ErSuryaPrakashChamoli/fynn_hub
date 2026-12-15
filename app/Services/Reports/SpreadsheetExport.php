<?php

namespace App\Services\Reports;

use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Writes rows to an Excel workbook. Text is always written as text, never
 * as a formula, whatever it starts with; numbers stay numbers.
 */
class SpreadsheetExport
{
    public const string MimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * @param  list<string>  $headers
     * @param  iterable<array<int|string, mixed>>  $rows
     */
    public function download(string $filename, array $headers, iterable $rows): BinaryFileResponse
    {
        return response()
            ->download($this->toFile($headers, $rows), $filename, ['Content-Type' => self::MimeType])
            ->deleteFileAfterSend();
    }

    /**
     * Write a workbook to a temporary file, which the caller removes.
     *
     * @param  list<string>  $headers
     * @param  iterable<array<int|string, mixed>>  $rows
     */
    public function toFile(array $headers, iterable $rows): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fli-xlsx-');
        $writer = new Writer;
        $writer->openToFile($path);
        $bold = (new Style)->setFontBold();

        try {
            $writer->addRow(new Row(array_map(fn (string $header): Cell => new StringCell($header, $bold), $headers)));

            foreach ($rows as $row) {
                $writer->addRow(new Row(array_map(self::cell(...), array_values($row))));
            }
        } finally {
            $writer->close();
        }

        return $path;
    }

    public static function cell(mixed $value): Cell
    {
        return match (true) {
            $value === null, $value === '' => new EmptyCell(null, null),
            is_bool($value) => new StringCell($value ? 'Yes' : 'No', null),
            is_int($value), is_float($value) => new NumericCell($value, null),
            $value instanceof DateTimeInterface => new StringCell($value->format('Y-m-d H:i:s'), null),
            default => new StringCell((string) $value, null),
        };
    }
}
