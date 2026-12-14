<?php

namespace App\Services\Content\Scanning;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Scans files with a ClamAV daemon (clamd) over its INSTREAM protocol: the
 * file is streamed in length-prefixed chunks, so it works for local and
 * cloud disks alike, and clamd needs no access to the file system.
 *
 * clamd's StreamMaxLength must be at least the largest allowed upload;
 * larger files come back as a failed scan, never as clean.
 */
class ClamAvScanner implements MalwareScanner
{
    public function __construct(
        private string $socket,
        private int $timeoutSeconds = 120,
        private int $chunkBytes = 1_048_576,
    ) {}

    public function scan(string $disk, string $path): ScanResult
    {
        $file = Storage::disk($disk)->readStream($path);

        if (! is_resource($file)) {
            return ScanResult::failed('The file could not be read.');
        }

        $connection = @stream_socket_client($this->socket, $errorCode, $errorMessage, $this->timeoutSeconds);

        if (! is_resource($connection)) {
            fclose($file);

            return ScanResult::failed("The scanner could not be reached ({$errorCode}: {$errorMessage}).");
        }

        try {
            return $this->scanStream($connection, $file);
        } finally {
            fclose($connection);
            fclose($file);
        }
    }

    /**
     * Send a file over an open clamd connection and read the verdict.
     *
     * @param  resource  $connection
     * @param  resource  $file
     */
    public function scanStream($connection, $file): ScanResult
    {
        stream_set_timeout($connection, $this->timeoutSeconds);

        if ($this->write($connection, "zINSTREAM\0")) {
            while (! feof($file)) {
                $chunk = fread($file, $this->chunkBytes);

                if ($chunk === false) {
                    return ScanResult::failed('The file could not be read.');
                }

                if ($chunk === '') {
                    continue;
                }

                if (! $this->write($connection, pack('N', strlen($chunk)).$chunk)) {
                    break;
                }
            }

            $this->write($connection, pack('N', 0));
        }

        return self::parse($this->readReply($connection));
    }

    /**
     * Turn clamd's reply into a result. Anything but an explicit OK or
     * FOUND is a failure, never a pass.
     */
    public static function parse(string $reply): ScanResult
    {
        $reply = trim($reply, "\0\r\n ");

        if ($reply === 'stream: OK') {
            return ScanResult::clean();
        }

        if (preg_match('/^stream: (.+) FOUND$/', $reply, $matches) === 1) {
            return ScanResult::infected($matches[1]);
        }

        return ScanResult::failed($reply === '' ? 'The scanner gave no answer.' : 'The scanner answered: '.Str::limit($reply, 200));
    }

    /**
     * @param  resource  $connection
     */
    private function write($connection, string $data): bool
    {
        while ($data !== '') {
            $written = @fwrite($connection, $data);

            if ($written === false || $written === 0) {
                return false;
            }

            $data = substr($data, $written);
        }

        return true;
    }

    /**
     * @param  resource  $connection
     */
    private function readReply($connection): string
    {
        $reply = '';

        while (! feof($connection) && ! str_contains($reply, "\0") && strlen($reply) < 4096) {
            $part = fread($connection, 1024);

            if ($part === false || ($part === '' && (stream_get_meta_data($connection)['timed_out'] ?? false))) {
                break;
            }

            $reply .= $part;
        }

        return $reply;
    }
}
