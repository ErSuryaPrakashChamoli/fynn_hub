<?php

namespace App\Services\Content\Media;

use App\Models\AssetVersion;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Reads a clean video or audio file's duration, codec and frame size with
 * ffprobe, so posts can be checked against each platform's limits. Does
 * nothing when ffprobe is not configured (FLI_FFPROBE_PATH). Files on
 * cloud disks are copied to a temporary file first (LocalMediaFile).
 */
class MediaProbe
{
    public function isEnabled(): bool
    {
        return filled(config('fynnhub.social.ffprobe'));
    }

    /**
     * Probe the file and store what was found on the version.
     */
    public function probe(AssetVersion $version): bool
    {
        if (! $this->isEnabled() || ! preg_match('#^(video|audio)/#', (string) $version->mime_type)) {
            return false;
        }

        try {
            $details = LocalMediaFile::use($version->disk, $version->path, fn (string $path): ?array => $this->inspectFile($path));

            if ($details === null) {
                return false;
            }

            $version->forceFill([...$details, 'probed_at' => now()])->save();

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * What ffprobe finds in a local file, or null when it is not configured
     * or cannot read the file.
     *
     * @return array{duration_ms: ?int, codec: ?string, width?: int, height?: int}|null
     */
    public function inspectFile(string $path): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $result = Process::timeout(60)->run([
            (string) config('fynnhub.social.ffprobe'),
            '-v', 'error',
            '-print_format', 'json',
            '-show_format',
            '-show_streams',
            $path,
        ]);

        return $result->failed() ? null : self::parse($result->output());
    }

    /**
     * Turn ffprobe's JSON into the stored details.
     *
     * @return array{duration_ms: ?int, codec: ?string, width?: int, height?: int}|null
     */
    public static function parse(string $json): ?array
    {
        $data = json_decode($json, true);

        if (! is_array($data)) {
            return null;
        }

        $streams = collect($data['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video');
        $main = $video ?? $streams->firstWhere('codec_type', 'audio');
        $duration = $data['format']['duration'] ?? $main['duration'] ?? null;

        $details = [
            'duration_ms' => is_numeric($duration) ? (int) round((float) $duration * 1000) : null,
            'codec' => isset($main['codec_name']) ? mb_substr((string) $main['codec_name'], 0, 40) : null,
        ];

        if (isset($video['width'], $video['height'])) {
            $details['width'] = (int) $video['width'];
            $details['height'] = (int) $video['height'];
        }

        return $details;
    }
}
