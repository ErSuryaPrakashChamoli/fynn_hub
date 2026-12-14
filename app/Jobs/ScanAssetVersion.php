<?php

namespace App\Jobs;

use App\Enums\AssetScanStatus;
use App\Models\AssetVersion;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Scanning\MalwareScanner;
use App\Services\Content\Scanning\ScanResult;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Scans one uploaded file. An unreachable scanner is retried; after the
 * last attempt the file stays quarantined as "scan failed".
 */
class ScanAssetVersion implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public int $uniqueFor = 900;

    /**
     * @var list<int>
     */
    public array $backoff = [60, 300];

    public function __construct(public int $assetVersionId)
    {
        $this->onQueue('assets');
    }

    public function uniqueId(): string
    {
        return 'asset-scan:'.$this->assetVersionId;
    }

    public function handle(MalwareScanner $scanner, AssetLibrary $library): void
    {
        $version = AssetVersion::query()->withoutGlobalScopes()->find($this->assetVersionId);

        if ($version === null || ! in_array($version->scan_status, [AssetScanStatus::Pending, AssetScanStatus::Failed, AssetScanStatus::NotScanned], true)) {
            return;
        }

        TenantContext::run($version->organization_id, function () use ($scanner, $library, $version): void {
            $result = $scanner->scan($version->disk, $version->path);

            if ($result->status === AssetScanStatus::Failed && $this->attempts() < $this->tries) {
                $this->release($this->backoff[$this->attempts() - 1] ?? 300);

                return;
            }

            $library->applyScan($version, $result);
        });
    }

    public function failed(?Throwable $exception): void
    {
        $version = AssetVersion::query()->withoutGlobalScopes()->find($this->assetVersionId);

        if ($version === null || $version->scan_status !== AssetScanStatus::Pending) {
            return;
        }

        TenantContext::run($version->organization_id, fn () => app(AssetLibrary::class)->applyScan(
            $version,
            ScanResult::failed('The scan stopped: '.($exception?->getMessage() ?? 'unknown error')),
        ));
    }
}
