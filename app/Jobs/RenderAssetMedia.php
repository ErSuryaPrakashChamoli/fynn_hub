<?php

namespace App\Jobs;

use App\Enums\RenditionStatus;
use App\Models\AssetRendition;
use App\Services\Content\Media\VideoProcessor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Makes one file from a clean video (thumbnail, preview or platform
 * version) on the long-running "assets" queue. An FFmpeg error is recorded
 * at once, since running it again on the same file gives the same error;
 * a storage error is retried once.
 */
class RenderAssetMedia implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 900;

    public int $uniqueFor = 1800;

    /**
     * @var list<int>
     */
    public array $backoff = [120];

    public function __construct(public int $assetRenditionId)
    {
        $this->onQueue('assets');
    }

    public function uniqueId(): string
    {
        return 'asset-render:'.$this->assetRenditionId;
    }

    public function handle(VideoProcessor $processor): void
    {
        $rendition = AssetRendition::query()->withoutGlobalScopes()->find($this->assetRenditionId);

        if ($rendition === null || $rendition->status !== RenditionStatus::Pending) {
            return;
        }

        TenantContext::run($rendition->organization_id, fn () => $processor->render($rendition));
    }

    public function failed(?Throwable $exception): void
    {
        $rendition = AssetRendition::query()->withoutGlobalScopes()->find($this->assetRenditionId);

        if ($rendition === null || $rendition->status !== RenditionStatus::Pending) {
            return;
        }

        TenantContext::run($rendition->organization_id, fn () => app(VideoProcessor::class)->fail(
            $rendition,
            'Processing stopped: '.($exception?->getMessage() ?? 'unknown error'),
        ));
    }
}
