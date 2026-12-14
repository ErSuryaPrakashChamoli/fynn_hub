<?php

use App\Enums\AssetScanStatus;
use App\Models\AssetVersion;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Scanning\ScanResult;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
});

/**
 * What ffprobe prints for a 1080x1920 H.264 reel of 12.5 seconds.
 */
function ffprobeOutput(): string
{
    return json_encode([
        'streams' => [
            ['codec_type' => 'audio', 'codec_name' => 'aac', 'duration' => '12.48'],
            ['codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1080, 'height' => 1920, 'duration' => '12.5'],
        ],
        'format' => ['duration' => '12.500000'],
    ]);
}

it('stores a clean video\'s length, codec and frame size once the scan passes', function () {
    config(['fynnhub.social.ffprobe' => '/usr/bin/ffprobe']);
    Process::fake(['*' => Process::result(ffprobeOutput())]);
    $version = AssetVersion::factory()->create(['mime_type' => 'video/mp4', 'scan_status' => AssetScanStatus::Pending, 'width' => null, 'height' => null]);
    Storage::disk('local')->put($version->path, 'video bytes');

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    expect($version->fresh())
        ->duration_ms->toBe(12500)
        ->codec->toBe('h264')
        ->width->toBe(1080)
        ->height->toBe(1920)
        ->probed_at->not->toBeNull();
    Process::assertRan(fn (PendingProcess $process): bool => $process->command[0] === '/usr/bin/ffprobe' && end($process->command) === Storage::disk('local')->path($version->path));
});

it('does not probe images, infected files, or anything without ffprobe configured', function (?string $ffprobe, string $mime, ScanResult $result) {
    config(['fynnhub.social.ffprobe' => $ffprobe]);
    Process::fake();
    $version = AssetVersion::factory()->create(['mime_type' => $mime, 'scan_status' => AssetScanStatus::Pending]);
    Storage::disk('local')->put($version->path, 'bytes');

    app(AssetLibrary::class)->applyScan($version, $result);

    Process::assertNothingRan();
    expect($version->fresh()->probed_at)->toBeNull();
})->with([
    'ffprobe not configured' => [null, 'video/mp4', ScanResult::clean()],
    'an image' => ['/usr/bin/ffprobe', 'image/png', ScanResult::clean()],
    'an infected video' => ['/usr/bin/ffprobe', 'video/mp4', ScanResult::infected('Eicar-Test-Signature')],
]);

it('keeps a video usable when ffprobe cannot read it', function () {
    config(['fynnhub.social.ffprobe' => '/usr/bin/ffprobe']);
    Process::fake(['*' => Process::result('', 'Invalid data found', 1)]);
    $version = AssetVersion::factory()->create(['mime_type' => 'video/mp4', 'scan_status' => AssetScanStatus::Pending]);
    Storage::disk('local')->put($version->path, 'not a video');

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    expect($version->fresh())->scan_status->toBe(AssetScanStatus::Clean)->duration_ms->toBeNull();
});
