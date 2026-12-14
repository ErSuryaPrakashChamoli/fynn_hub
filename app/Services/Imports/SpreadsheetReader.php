<?php

namespace App\Services\Imports;

use DateTimeInterface;
use Generator;
use OpenSpout\Reader\CSV\Options as CsvOptions;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Options as XlsxOptions;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;

/**
 * Reads the first sheet of a CSV or Excel (.xlsx) file as text. Row 1 holds
 * the column headers; data rows keep their spreadsheet row numbers, so a
 * row reported as failed can be found in the file.
 */
class SpreadsheetReader
{
    public const int MaxColumns = 100;

    /**
     * The format to read a file as, from its name; null when unsupported.
     */
    public static function formatFor(string $fileName): ?string
    {
        return match (strtolower(pathinfo($fileName, PATHINFO_EXTENSION))) {
            'csv', 'txt' => 'csv',
            'xlsx' => 'xlsx',
            default => null,
        };
    }

    /**
     * The column headers: unique, trimmed, and named "Column N" when blank.
     *
     * @return list<string>
     *
     * @throws RuntimeException when the file has no header row or too many columns
     */
    public function headers(string $path, string $format): array
    {
        foreach ($this->rawRows($path, $format) as $values) {
            $values = $this->trimTrailingBlanks($values);

            if ($values === []) {
                continue;
            }

            if (count($values) > self::MaxColumns) {
                throw new RuntimeException('The file has more than '.self::MaxColumns.' columns.');
            }

            return $this->uniqueHeaders($values);
        }

        throw new RuntimeException('The file is empty: the first row must hold the column headers.');
    }

    /**
     * Data rows as spreadsheet row number => [header => value]. Blank rows
     * are skipped.
     *
     * @param  list<string>  $headers
     * @return Generator<int, array<string, string>>
     */
    public function rows(string $path, string $format, array $headers): Generator
    {
        $seenHeader = false;

        foreach ($this->rawRows($path, $format) as $number => $values) {
            if (! $seenHeader) {
                $seenHeader = $this->trimTrailingBlanks($values) !== [];

                continue;
            }

            if (implode('', $values) === '') {
                continue;
            }

            $row = [];

            foreach ($headers as $index => $header) {
                $row[$header] = $values[$index] ?? '';
            }

            yield $number => $row;
        }
    }

    /**
     * @return Generator<int, list<string>>
     */
    private function rawRows(string $path, string $format): Generator
    {
        $reader = $this->reader($path, $format);
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $number = 0;

                foreach ($sheet->getRowIterator() as $row) {
                    $number++;

                    yield $number => array_map($this->text(...), $row->toArray());
                }

                break;
            }
        } finally {
            $reader->close();
        }
    }

    private function reader(string $path, string $format): ReaderInterface
    {
        if ($format === 'xlsx') {
            $options = new XlsxOptions;
            $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
            $options->SHOULD_FORMAT_DATES = false;

            return new XlsxReader($options);
        }

        $options = new CsvOptions;
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $options->FIELD_DELIMITER = $this->delimiter($path);

        return new CsvReader($options);
    }

    /**
     * Comma unless the first line has more semicolons or tabs (spreadsheets
     * saved with a European locale).
     */
    private function delimiter(string $path): string
    {
        $handle = fopen($path, 'r');
        $line = $handle === false ? '' : (string) fgets($handle);

        if ($handle !== false) {
            fclose($handle);
        }

        $counts = [',' => substr_count($line, ','), ';' => substr_count($line, ';'), "\t" => substr_count($line, "\t")];
        arsort($counts);
        $best = (string) array_key_first($counts);

        return $counts[$best] > 0 ? $best : ',';
    }

    private function text(mixed $value): string
    {
        $text = match (true) {
            $value === null => '',
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            is_float($value) && floor($value) === $value && abs($value) < 1e15 => sprintf('%.0f', $value),
            is_scalar($value) => (string) $value,
            default => '',
        };

        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }

        return mb_substr(trim($text), 0, 2048);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function trimTrailingBlanks(array $values): array
    {
        while ($values !== [] && end($values) === '') {
            array_pop($values);
        }

        return $values;
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function uniqueHeaders(array $values): array
    {
        $headers = [];

        foreach ($values as $index => $value) {
            $header = $value === '' ? 'Column '.($index + 1) : mb_substr($value, 0, 100);
            $candidate = $header;

            for ($copy = 2; in_array($candidate, $headers, true); $copy++) {
                $candidate = "{$header} ({$copy})";
            }

            $headers[] = $candidate;
        }

        return $headers;
    }
}
