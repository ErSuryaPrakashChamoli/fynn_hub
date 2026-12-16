<?php

use App\Enums\AssetScanStatus;
use App\Enums\RenditionKind;
use App\Enums\RenditionStatus;
use App\Models\AssetRendition;
use App\Models\AssetVersion;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Scanning\ScanResult;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

/*
 * These tests run the real FFmpeg and ffprobe, named by FLI_TEST_FFMPEG_PATH
 * and FLI_TEST_FFPROBE_PATH. CI installs FFmpeg and sets both; on a machine
 * without FFmpeg they are skipped, and the tests with a faked FFmpeg
 * (VideoProcessorTest) still cover the behaviour around it.
 */
beforeEach(function () {
    $ffmpeg = getenv('FLI_TEST_FFMPEG_PATH') ?: null;
    $ffprobe = getenv('FLI_TEST_FFPROBE_PATH') ?: null;

    if ($ffmpeg === null || $ffprobe === null) {
        $this->markTestSkipped('Needs FFmpeg: set FLI_TEST_FFMPEG_PATH and FLI_TEST_FFPROBE_PATH (CI does).');
    }

    Storage::fake('local');
    config(['fynnhub.assets.ffmpeg' => $ffmpeg, 'fynnhub.social.ffprobe' => $ffprobe]);
});

/**
 * Make a short test-pattern video with FFmpeg and store it as a version
 * waiting for its scan.
 */
function generatedVideo(int $width, int $height, bool $withSound): AssetVersion
{
    $version = AssetVersion::factory()->create([
        'mime_type' => 'video/mp4',
        'original_name' => 'pattern.mp4',
        'path' => 'assets/test/pattern-'.$width.'x'.$height.'.mp4',
        'width' => null,
        'height' => null,
        'scan_status' => AssetScanStatus::Pending,
    ]);
    $path = Storage::disk('local')->path($version->path);
    @mkdir(dirname($path), 0777, true);

    Process::run([
        (string) config('fynnhub.assets.ffmpeg'), '-nostdin', '-loglevel', 'error', '-y',
        '-f', 'lavfi', '-i', "testsrc=size={$width}x{$height}:rate=25",
        ...($withSound ? ['-f', 'lavfi', '-i', 'sine=frequency=440'] : []),
        '-t', '3', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', ...($withSound ? ['-c:a', 'aac', '-shortest'] : []),
        $path,
    ])->throw();

    return $version;
}

it('makes every file from a real video at the promised sizes and keeps the original byte for byte', function (int $width, int $height, array $preview) {
    $version = generatedVideo($width, $height, withSound: $width > $height);
    $checksum = hash_file('sha256', Storage::disk('local')->path($version->path));

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    $renditions = AssetRendition::query()->get()->keyBy(fn (AssetRendition $rendition): string => $rendition->kind->value);
    expect($version->fresh())->duration_ms->toBeBetween(2900, 3100)->width->toBe($width)->height->toBe($height)
        ->and($renditions)->toHaveCount(5)
        ->and($renditions->every(fn (AssetRendition $rendition): bool => $rendition->status === RenditionStatus::Ready))->toBeTrue()
        ->and(array_slice((array) getimagesize(Storage::disk('local')->path($renditions['thumbnail']->path)), 0, 2))->toBe($preview)
        ->and($renditions['preview'])->width->toBe($preview[0])->height->toBe($preview[1])->duration_ms->toBeBetween(2900, 3100)
        ->and(hash_file('sha256', Storage::disk('local')->path($version->path)))->toBe($checksum);

    foreach ([RenditionKind::Vertical, RenditionKind::Square, RenditionKind::Landscape] as $kind) {
        expect($renditions[$kind->value])
            ->width->toBe($kind->frame()[0])
            ->height->toBe($kind->frame()[1])
            ->duration_ms->toBeBetween(2900, 3100)
            ->size->toBe(Storage::disk('local')->size($renditions[$kind->value]->path));
    }
})->with([
    'landscape with sound' => [1280, 720, [640, 360]],
    'portrait without sound' => [720, 1280, [360, 640]],
]);

it('records FFmpeg\'s own error for a video whose upload was cut off', function () {
    $version = generatedVideo(1280, 720, withSound: false);
    $path = Storage::disk('local')->path($version->path);
    file_put_contents($path, substr((string) file_get_contents($path), 0, 2048));

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    expect(AssetRendition::query()->where('status', RenditionStatus::Failed)->count())->toBe(5)
        ->and(AssetRendition::query()->first()->error)->toContain('Invalid data found when processing input');
});
