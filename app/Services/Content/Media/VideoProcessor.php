<?php

namespace App\Services\Content\Media;

use App\Enums\RenditionKind;
use App\Enums\RenditionStatus;
use App\Jobs\RenderAssetMedia;
use App\Models\AssetRendition;
use App\Models\AssetVersion;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Makes, with FFmpeg, the files a clean video needs on its way to the
 * platforms: a thumbnail, a short preview to watch in the panel, and
 * versions framed 9:16, 1:1 and 16:9. Each file is its own queued job and
 * its own row, so one failure shows its reason and can be tried again
 * without redoing the rest. Output is written to a temporary file and
 * then stored beside the original, which is only ever read. Does nothing
 * when FFmpeg is not configured (FLI_FFMPEG_PATH).
 */
class VideoProcessor
{
    public function __construct(private MediaProbe $probe) {}

    public function isEnabled(): bool
    {
        return filled(config('fynnhub.assets.ffmpeg'));
    }

    /**
     * Queue the files a clean video still lacks. With $retry, files that
     * failed are made again too. Returns how many were queued.
     */
    public function queue(AssetVersion $version, bool $retry = false): int
    {
        if (! $this->isEnabled() || ! $version->isVideo() || ! $version->isUsable()) {
            return 0;
        }

        $queued = 0;

        foreach (RenditionKind::cases() as $kind) {
            $rendition = AssetRendition::query()->firstOrCreate(
                ['asset_version_id' => $version->getKey(), 'kind' => $kind],
                ['organization_id' => $version->organization_id, 'status' => RenditionStatus::Pending],
            );

            if ($rendition->status === RenditionStatus::Ready || ($rendition->status === RenditionStatus::Failed && ! $retry)) {
                continue;
            }

            $rendition->forceFill(['status' => RenditionStatus::Pending, 'error' => null])->save();
            RenderAssetMedia::dispatch($rendition->getKey())->afterCommit();
            $queued++;
        }

        return $queued;
    }

    /**
     * Make one file and store it, or record why it could not be made.
     */
    public function render(AssetRendition $rendition): void
    {
        $version = $rendition->version;

        if ($version === null || ! $version->isUsable()) {
            $this->fail($rendition, 'The original video is no longer available.');

            return;
        }

        $output = tempnam(sys_get_temp_dir(), 'fli-render-').'.'.$rendition->kind->extension();

        try {
            $error = LocalMediaFile::use($version->disk, $version->path, function (string $input) use ($rendition, $version, $output): ?string {
                $result = Process::timeout((int) config('fynnhub.assets.video.timeout_seconds'))
                    ->run(self::command((string) config('fynnhub.assets.ffmpeg'), $rendition->kind, $input, $output, $version->duration_ms));

                if ($result->failed()) {
                    return self::lastLine($result->errorOutput()) ?? "FFmpeg stopped with exit code {$result->exitCode()}.";
                }

                return is_file($output) && filesize($output) > 0 ? null : 'FFmpeg finished without writing a file.';
            });

            if ($error !== null) {
                $this->fail($rendition, $error);

                return;
            }

            $this->store($rendition, $version, $output);
        } finally {
            @unlink($output);
            @unlink(Str::beforeLast($output, '.'));
        }
    }

    /**
     * Record that a file could not be made.
     */
    public function fail(AssetRendition $rendition, string $error): void
    {
        $rendition->forceFill([
            'status' => RenditionStatus::Failed,
            'error' => mb_substr($error, 0, 300),
            'processed_at' => now(),
        ])->save();
    }

    /**
     * The FFmpeg command for one file. Input and output are local paths;
     * the original is only read.
     *
     * @return list<string>
     */
    public static function command(string $ffmpeg, RenditionKind $kind, string $input, string $output, ?int $durationMs): array
    {
        $longSide640 = "scale='if(gte(iw,ih),640,-2)':'if(gte(iw,ih),-2,640)'";
        $base = [$ffmpeg, '-nostdin', '-hide_banner', '-loglevel', 'error', '-y'];
        $video = ['-c:v', 'libx264', '-preset', 'veryfast', '-pix_fmt', 'yuv420p'];

        if ($kind === RenditionKind::Thumbnail) {
            return [...$base, '-ss', self::thumbnailSecond($durationMs), '-i', $input, '-frames:v', '1', '-vf', $longSide640, '-q:v', '3', $output];
        }

        if ($kind === RenditionKind::Preview) {
            return [
                ...$base, '-i', $input, '-t', (string) config('fynnhub.assets.video.preview_seconds'),
                '-map', '0:v:0', '-map', '0:a:0?', '-vf', $longSide640,
                ...$video, '-crf', '30', '-c:a', 'aac', '-b:a', '64k', '-movflags', '+faststart', $output,
            ];
        }

        [$width, $height] = $kind->frame();

        return [
            ...$base, '-i', $input,
            '-map', '0:v:0', '-map', '0:a:0?',
            '-vf', "scale={$width}:{$height}:force_original_aspect_ratio=decrease,pad={$width}:{$height}:(ow-iw)/2:(oh-ih)/2:color=black,setsar=1",
            ...$video, '-crf', '23', '-c:a', 'aac', '-b:a', '128k', '-movflags', '+faststart', $output,
        ];
    }

    /**
     * Where the thumbnail is taken: one second in, or halfway through a
     * shorter video, so it is not the black first frame.
     */
    private static function thumbnailSecond(?int $durationMs): string
    {
        $seconds = $durationMs === null ? 1.0 : min(1.0, $durationMs / 2000);

        return number_format($seconds, 3, '.', '');
    }

    private function store(AssetRendition $rendition, AssetVersion $version, string $output): void
    {
        $kind = $rendition->kind;
        $path = sprintf('%s/%d/renditions/%d/%s.%s', config('fynnhub.assets.directory'), $version->organization_id, $version->getKey(), $kind->value, $kind->extension());

        $stream = fopen($output, 'rb');
        $isStored = Storage::disk($version->disk)->put($path, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        if ($isStored === false) {
            throw new RuntimeException('The finished file could not be stored.');
        }

        $details = $kind === RenditionKind::Thumbnail ? $this->imageSize($output) : ($this->probe->inspectFile($output) ?? []);

        $rendition->forceFill([
            'status' => RenditionStatus::Ready,
            'disk' => $version->disk,
            'path' => $path,
            'mime_type' => $kind->mimeType(),
            'size' => (int) filesize($output),
            'width' => $details['width'] ?? $kind->frame()[0] ?? null,
            'height' => $details['height'] ?? $kind->frame()[1] ?? null,
            'duration_ms' => $details['duration_ms'] ?? null,
            'error' => null,
            'processed_at' => now(),
        ])->save();
    }

    /**
     * @return array{width?: int, height?: int}
     */
    private function imageSize(string $path): array
    {
        $size = @getimagesize($path);

        return $size === false ? [] : ['width' => $size[0], 'height' => $size[1]];
    }

    private static function lastLine(string $text): ?string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $text) ?: [])));

        return $lines === [] ? null : end($lines);
    }
}
