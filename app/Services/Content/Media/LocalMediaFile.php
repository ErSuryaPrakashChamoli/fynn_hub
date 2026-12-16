<?php

namespace App\Services\Content\Media;

use Closure;
use Illuminate\Support\Facades\Storage;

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
        if (config("filesystems.disks.{$disk}.driver") === 'local') {
            return $callback(Storage::disk($disk)->path($path));
        }

        $temporary = (string) tempnam(sys_get_temp_dir(), 'fli-media-');

        try {
            $source = Storage::disk($disk)->readStream($path);
            $target = fopen($temporary, 'wb');
            stream_copy_to_stream($source, $target);
            fclose($source);
            fclose($target);

            return $callback($temporary);
        } finally {
            @unlink($temporary);
        }
    }
}
