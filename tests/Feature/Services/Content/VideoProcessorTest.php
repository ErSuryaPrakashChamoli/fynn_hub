<?php

use App\Enums\AssetScanStatus;
use App\Enums\RenditionKind;
use App\Enums\RenditionStatus;
use App\Jobs\RenderAssetMedia;
use App\Models\Asset;
use App\Models\AssetRendition;
use App\Models\AssetVersion;
use App\Models\Organization;
use App\Models\User;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Media\VideoProcessor;
use App\Services\Content\Scanning\ScanResult;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    config(['fynnhub.assets.ffmpeg' => '/usr/bin/ffmpeg', 'fynnhub.social.ffprobe' => null]);
});

/**
 * Answer FFmpeg runs by writing the file it was asked for (a real 640x360
 * JPEG for the thumbnail), or by failing like FFmpeg on a broken input
 * when $fails says so.
 *
 * @param  (Closure(list<string>): bool)|null  $fails
 */
function fakeFfmpeg(?Closure $fails = null): void
{
    $frame = UploadedFile::fake()->image('frame.jpg', 640, 360);
    $jpeg = (string) file_get_contents($frame->getPathname());

    Process::fake(function (PendingProcess $process) use ($fails, $jpeg) {
        $command = $process->command;

        if ($fails !== null && $fails($command)) {
            return Process::result('', "[in#0 @ 0x5] Error opening input: Invalid data found when processing input\nError opening input files: Invalid data found when processing input\n", 183);
        }

        $output = end($command);
        file_put_contents($output, str_ends_with($output, '.jpg') ? $jpeg : 'rendered video');

        return Process::result();
    });
}

/**
 * A 12.5-second video waiting for its malware scan, stored on the disk.
 */
function videoAwaitingScan(array $attributes = []): AssetVersion
{
    $version = AssetVersion::factory()->create([
        'mime_type' => 'video/mp4',
        'original_name' => 'Launch Reel.mp4',
        'duration_ms' => 12_500,
        'scan_status' => AssetScanStatus::Pending,
        ...$attributes,
    ]);
    Storage::disk($version->disk)->put($version->path, 'original video bytes');

    return $version;
}

it('makes a thumbnail, a preview and the 9:16, 1:1 and 16:9 versions of a clean video and leaves the original untouched', function () {
    fakeFfmpeg();
    $version = videoAwaitingScan();

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    $renditions = $version->renditions()->get()->keyBy(fn (AssetRendition $rendition): string => $rendition->kind->value);
    expect($renditions)->toHaveCount(5)
        ->and($renditions->every(fn (AssetRendition $rendition): bool => $rendition->status === RenditionStatus::Ready))->toBeTrue()
        ->and($renditions['thumbnail'])->path->toBe("assets/{$this->organization->id}/renditions/{$version->id}/thumbnail.jpg")
        ->mime_type->toBe('image/jpeg')->width->toBe(640)->height->toBe(360)
        ->and($renditions['vertical'])->path->toBe("assets/{$this->organization->id}/renditions/{$version->id}/vertical.mp4")
        ->mime_type->toBe('video/mp4')->width->toBe(1080)->height->toBe(1920)->size->toBe(14)
        ->and($renditions['square'])->width->toBe(1080)->height->toBe(1080)
        ->and($renditions['landscape'])->width->toBe(1920)->height->toBe(1080)
        ->and(Storage::disk('local')->get($renditions['landscape']->path))->toBe('rendered video')
        ->and(Storage::disk('local')->get($version->path))->toBe('original video bytes');

    $original = Storage::disk('local')->path($version->path);
    Process::assertRan(fn (PendingProcess $process): bool => $process->command[0] === '/usr/bin/ffmpeg'
        && in_array($original, $process->command, true)
        && in_array('scale=1080:1920:force_original_aspect_ratio=decrease,pad=1080:1920:(ow-iw)/2:(oh-ih)/2:color=black,setsar=1', $process->command, true));
    Process::assertRan(fn (PendingProcess $process): bool => array_slice($process->command, 6, 4) === ['-ss', '1.000', '-i', $original]
        && str_ends_with(end($process->command), '.jpg'));
    Process::assertRan(fn (PendingProcess $process): bool => array_slice($process->command, 8, 2) === ['-t', '15']);
    Process::assertRanTimes(fn (PendingProcess $process): bool => ! in_array($original, array_slice($process->command, -1), true), 5);
});

it('takes the thumbnail halfway through a video shorter than two seconds', function () {
    fakeFfmpeg();
    $version = videoAwaitingScan(['duration_ms' => 1_200]);

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    Process::assertRan(fn (PendingProcess $process): bool => array_slice($process->command, 6, 2) === ['-ss', '0.600']);
});

it('does not process images, infected videos, or anything without FFmpeg configured', function (?string $ffmpeg, string $mime, ScanResult $result) {
    config(['fynnhub.assets.ffmpeg' => $ffmpeg]);
    fakeFfmpeg();
    $version = videoAwaitingScan(['mime_type' => $mime]);

    app(AssetLibrary::class)->applyScan($version, $result);

    Process::assertNothingRan();
    expect(AssetRendition::query()->count())->toBe(0);
})->with([
    'FFmpeg not configured' => [null, 'video/mp4', ScanResult::clean()],
    'an image' => ['/usr/bin/ffmpeg', 'image/png', ScanResult::clean()],
    'an infected video' => ['/usr/bin/ffmpeg', 'video/mp4', ScanResult::infected('Eicar-Test-Signature')],
]);

it('does not queue a video that has not passed its scan, even when asked directly', function (AssetScanStatus $status) {
    fakeFfmpeg();
    $version = videoAwaitingScan(['scan_status' => $status]);

    expect(app(VideoProcessor::class)->queue($version, retry: true))->toBe(0)
        ->and(AssetRendition::query()->count())->toBe(0);
    Process::assertNothingRan();
})->with([AssetScanStatus::Pending, AssetScanStatus::NotScanned, AssetScanStatus::Failed]);

it('records FFmpeg\'s error for the file it could not make and makes it again only when asked', function () {
    fakeFfmpeg(fn (array $command): bool => in_array('scale=1080:1080:force_original_aspect_ratio=decrease,pad=1080:1080:(ow-iw)/2:(oh-ih)/2:color=black,setsar=1', $command, true));
    $version = videoAwaitingScan();
    $processor = app(VideoProcessor::class);

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    $square = AssetRendition::query()->where('kind', RenditionKind::Square)->sole();
    expect($square)
        ->status->toBe(RenditionStatus::Failed)
        ->error->toBe('Error opening input files: Invalid data found when processing input')
        ->path->toBeNull()
        ->and(AssetRendition::query()->where('status', RenditionStatus::Ready)->count())->toBe(4)
        ->and($processor->queue($version->fresh()))->toBe(0);

    fakeFfmpeg();

    expect($processor->queue($version->fresh(), retry: true))->toBe(1)
        ->and($square->fresh())->status->toBe(RenditionStatus::Ready)->error->toBeNull();
    Process::assertRanTimes(fn (): bool => true, 6);
});

it('fails a file FFmpeg reported as made but did not write', function () {
    Process::fake(['*' => Process::result()]);
    $version = videoAwaitingScan();

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    expect(AssetRendition::query()->pluck('error')->unique()->all())->toBe(['FFmpeg finished without writing a file.'])
        ->and(AssetRendition::query()->where('status', RenditionStatus::Failed)->count())->toBe(5);
});

it('works on a temporary copy of a video on a cloud disk, stores the files there and removes the copy', function () {
    Storage::fake('s3');
    $inputs = [];
    Process::fake(function (PendingProcess $process) use (&$inputs) {
        $input = $process->command[array_search('-i', $process->command, true) + 1];
        $inputs[] = $input;
        expect(file_get_contents($input))->toBe('original video bytes');
        file_put_contents(end($process->command), 'rendered video');

        return Process::result();
    });
    $version = videoAwaitingScan(['disk' => 's3']);

    app(AssetLibrary::class)->applyScan($version, ScanResult::clean());

    $vertical = AssetRendition::query()->where('kind', RenditionKind::Vertical)->sole();
    expect($vertical)->status->toBe(RenditionStatus::Ready)->disk->toBe('s3')
        ->and(Storage::disk('s3')->get($vertical->path))->toBe('rendered video')
        ->and($inputs)->toHaveCount(5)
        ->and(collect($inputs)->filter(fn (string $input): bool => file_exists($input)))->toBeEmpty();
});

it('records why a file was not made when its job stops', function () {
    $rendition = AssetRendition::factory()->pending()->create();

    (new RenderAssetMedia($rendition->id))->failed(new RuntimeException('Disk quota exceeded'));

    expect($rendition->fresh())->status->toBe(RenditionStatus::Failed)->error->toBe('Processing stopped: Disk quota exceeded');
});

it('queues the files every organization\'s current clean videos still lack', function () {
    Queue::fake();
    $video = Asset::factory()->withVersion()->create(['type' => 'video']);
    $video->currentVersion->forceFill(['mime_type' => 'video/mp4'])->save();
    $failed = AssetRendition::factory()->failed()->create(['kind' => RenditionKind::Square, 'asset_version_id' => $video->current_version_id]);
    $image = Asset::factory()->withVersion()->create();
    $foreign = TenantContext::run(Organization::factory()->create(), function (): Asset {
        $asset = Asset::factory()->withVersion()->create(['type' => 'video']);
        $asset->currentVersion->forceFill(['mime_type' => 'video/quicktime'])->save();

        return $asset;
    });

    $this->artisan('fynnhub:videos-process')->expectsOutputToContain('9 files queued')->assertSuccessful();

    expect(AssetRendition::query()->withoutGlobalScopes()->where('asset_version_id', $foreign->current_version_id)->count())->toBe(5)
        ->and(AssetRendition::query()->where('asset_version_id', $image->current_version_id)->count())->toBe(0)
        ->and($failed->fresh()->status)->toBe(RenditionStatus::Failed);
    Queue::assertPushed(RenderAssetMedia::class, 9);

    $this->artisan('fynnhub:videos-process --retry-failed')->assertSuccessful();

    expect($failed->fresh()->status)->toBe(RenditionStatus::Pending);
    Queue::assertPushed(RenderAssetMedia::class, fn (RenderAssetMedia $job): bool => $job->assetRenditionId === $failed->id);
});

it('refuses to queue anything before FFmpeg is configured', function () {
    config(['fynnhub.assets.ffmpeg' => null]);

    $this->artisan('fynnhub:videos-process')->expectsOutputToContain('set FLI_FFMPEG_PATH')->assertFailed();
});

it('downloads only a ready platform version of the asset\'s current video', function (string $case) {
    $asset = Asset::factory()->withVersion()->create(['type' => 'video']);
    $asset->currentVersion->forceFill(['mime_type' => 'video/mp4'])->save();
    $rendition = match ($case) {
        'failed' => AssetRendition::factory()->failed()->create(['asset_version_id' => $asset->current_version_id]),
        'pending' => AssetRendition::factory()->pending()->create(['asset_version_id' => $asset->current_version_id]),
        'older version' => AssetRendition::factory()->create(),
    };

    app(AssetLibrary::class)->downloadRendition($asset->fresh(), $rendition, User::factory()->admin()->create());
})->with(['failed', 'pending', 'older version'])->throws(ValidationException::class, 'This version of the video is not ready.');

it('does not call a file ready when the disk could not keep it', function () {
    fakeFfmpeg();
    $version = videoAwaitingScan(['scan_status' => AssetScanStatus::Clean]);
    $rendition = AssetRendition::factory()->create(['asset_version_id' => $version->id, 'kind' => RenditionKind::Preview, 'status' => RenditionStatus::Pending]);
    Storage::disk('local')->makeDirectory(config('fynnhub.assets.directory')."/{$version->organization_id}/renditions/{$version->id}/".RenditionKind::Preview->value.'.'.RenditionKind::Preview->extension());

    expect(fn () => app(VideoProcessor::class)->render($rendition))->toThrow(RuntimeException::class, 'could not be stored')
        ->and($rendition->fresh()->status)->toBe(RenditionStatus::Pending);
});
