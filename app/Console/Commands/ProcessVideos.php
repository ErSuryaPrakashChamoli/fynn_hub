<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\AssetVersion;
use App\Services\Content\Media\VideoProcessor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:videos-process {--retry-failed : Also make again the files that failed}')]
#[Description('Queue the thumbnail, preview and platform versions every current clean video still lacks, in every organization (run after installing FFmpeg)')]
class ProcessVideos extends Command
{
    public function handle(VideoProcessor $processor): int
    {
        if (! $processor->isEnabled()) {
            $this->components->error('FFmpeg is not configured: set FLI_FFMPEG_PATH first.');

            return self::FAILURE;
        }

        $queued = 0;

        AssetVersion::query()
            ->withoutGlobalScopes()
            ->whereIn('id', Asset::query()->withoutGlobalScopes()->whereNull('archived_at')->whereNotNull('current_version_id')->select('current_version_id'))
            ->where('mime_type', 'like', 'video/%')
            ->orderBy('id')
            ->each(function (AssetVersion $version) use ($processor, &$queued): void {
                $queued += TenantContext::run($version->organization_id, fn (): int => $processor->queue($version, retry: (bool) $this->option('retry-failed')));
            });

        $this->components->info("{$queued} files queued for processing.");

        return self::SUCCESS;
    }
}
