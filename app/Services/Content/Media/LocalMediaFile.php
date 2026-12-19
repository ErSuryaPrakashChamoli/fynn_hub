<?php

namespace App\Services\Content\Media;

use Closure;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Gives media tools, which read files from a path, a stored file: the file
 * itself on a local disk, or a temporary copy of a file on a cloud disk,
 * deleted when the work is done.
 */
class LocalMediaFile
{
    /**
     * @template TResult
     *
     * @param  Closure(string): TResult  $callback  receives the local path
     * @return TResult
     */
    public static function use(string $disk, string $path, Closure $callback): mixed
    {
        [$file, $isTemporary] = self::open($disk, $path);

        try {
            return $callback($file);
        } finally {
            if ($isTemporary) {
                @unlink($file);
            }
        }
    }

    /**
     * The local path of a stored file, and whether it is a temporary copy
     * the caller has to delete.
     *
     * @return array{string, bool}
     *
     * @throws RuntimeException when the file cannot be fetched
     */
    public static function open(string $disk, string $path): array
    {
        if (config("filesystems.disks.{$disk}.driver") === 'local') {
            return [Storage::disk($disk)->path($path), false];
        }

        $source = Storage::disk($disk)->readStream($path);

        if (! is_resource($source)) {
            throw new RuntimeException('The stored file could not be read.');
        }

        $temporary = (string) tempnam(sys_get_temp_dir(), 'fli-media-');
        $copied = @file_put_contents($temporary, $source);
        fclose($source);

        if ($copied === false) {
            @unlink($temporary);

            throw new RuntimeException('The stored file could not be copied to this server.');
        }

        return [$temporary, true];
    }
}
