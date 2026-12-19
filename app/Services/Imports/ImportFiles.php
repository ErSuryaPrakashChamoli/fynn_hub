<?php

namespace App\Services\Imports;

use App\Services\Content\Media\LocalMediaFile;
use Closure;
use Generator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Reads uploaded spreadsheets from the imports disk. The spreadsheet
 * reader needs a file on this machine, so a file kept in a bucket is
 * fetched into a temporary copy, deleted as soon as it has been read.
 */
class ImportFiles
{
    public function __construct(private SpreadsheetReader $reader) {}

    public function exists(?string $path): bool
    {
        return $path !== null && Storage::disk((string) config('fynnhub.imports.disk'))->exists($path);
    }

    /**
     * Delete an uploaded file. False, with the reason reported, when the
     * storage refused: the file is then still there.
     */
    public function delete(string $path): bool
    {
        return rescue(fn (): bool => Storage::disk((string) config('fynnhub.imports.disk'))->delete($path), false);
    }

    /**
     * Run a callback with a local path to an uploaded file.
     *
     * @template TResult
     *
     * @param  string  $path  path on the imports disk
     * @param  Closure(string): TResult  $callback
     * @return TResult
     */
    public function use(string $path, Closure $callback): mixed
    {
        return LocalMediaFile::use((string) config('fynnhub.imports.disk'), $path, $callback);
    }

    /**
     * The checksum and column headers of an uploaded file.
     *
     * @param  string  $path  path on the imports disk
     * @return array{string, list<string>}
     *
     * @throws ValidationException when it cannot be read as a spreadsheet
     */
    public function inspect(string $path, string $format): array
    {
        return $this->use($path, function (string $file) use ($format): array {
            try {
                return [(string) hash_file('sha256', $file), $this->reader->headers($file, $format)];
            } catch (Throwable $exception) {
                throw ValidationException::withMessages(['file' => 'The file could not be read: '.Str::limit($exception->getMessage(), 200)]);
            }
        });
    }

    /**
     * An uploaded file's data rows, as SpreadsheetReader::rows() gives them.
     *
     * @param  string  $path  path on the imports disk
     * @param  list<string>  $headers
     * @return Generator<int, array<string, string>>
     */
    public function rows(string $path, string $format, array $headers): Generator
    {
        [$file, $isTemporary] = LocalMediaFile::open((string) config('fynnhub.imports.disk'), $path);

        try {
            yield from $this->reader->rows($file, $format, $headers);
        } finally {
            if ($isTemporary) {
                @unlink($file);
            }
        }
    }
}
