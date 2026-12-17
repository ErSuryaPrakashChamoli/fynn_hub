<?php

namespace App\Console\Commands;

use App\Enums\AssetScanStatus;
use App\Jobs\ScanAssetVersion;
use App\Models\AssetVersion;
use App\Models\ClientDocument;
use App\Models\CreatorFile;
use App\Models\Expense;
use App\Services\Content\Scanning\ScannedUpload;
use App\Services\Content\Scanning\UploadScans;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

#[Signature('fynnhub:assets-rescan')]
#[Description('Queue a malware scan for every asset, client document and expense receipt that was not scanned or whose scan failed (run after configuring the scanner)')]
class RescanAssets extends Command
{
    private const Rescanned = [AssetScanStatus::NotScanned, AssetScanStatus::Failed];

    public function handle(UploadScans $scans): int
    {
        $queued = 0;

        AssetVersion::query()
            ->withoutGlobalScopes()
            ->whereIn('scan_status', self::Rescanned)
            ->orderBy('id')
            ->each(function (AssetVersion $version) use (&$queued): void {
                $version->forceFill(['scan_status' => AssetScanStatus::Pending])->save();
                ScanAssetVersion::dispatch($version->getKey());
                $queued++;
            });

        $requeue = function (Model&ScannedUpload $upload) use ($scans, &$queued): void {
            $upload->fillScan(AssetScanStatus::Pending);
            $upload->saveQuietly();
            $scans->queue($upload);
            $queued++;
        };

        ClientDocument::query()
            ->withoutGlobalScopes()
            ->whereIn('scan_status', self::Rescanned)
            ->orderBy('id')
            ->each($requeue);

        Expense::query()
            ->withoutGlobalScopes()
            ->whereNotNull('receipt_path')
            ->whereIn('receipt_scan_status', self::Rescanned)
            ->orderBy('id')
            ->each($requeue);

        CreatorFile::query()
            ->withoutGlobalScopes()
            ->whereIn('scan_status', self::Rescanned)
            ->orderBy('id')
            ->each($requeue);

        $this->components->info("{$queued} files queued for scanning.");

        return self::SUCCESS;
    }
}
