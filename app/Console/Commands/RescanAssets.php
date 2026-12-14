<?php

namespace App\Console\Commands;

use App\Enums\AssetScanStatus;
use App\Jobs\ScanAssetVersion;
use App\Models\AssetVersion;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:assets-rescan')]
#[Description('Queue a malware scan for every file that was not scanned or whose scan failed (run after configuring the scanner)')]
class RescanAssets extends Command
{
    public function handle(): int
    {
        $queued = 0;

        AssetVersion::query()
            ->withoutGlobalScopes()
            ->whereIn('scan_status', [AssetScanStatus::NotScanned, AssetScanStatus::Failed])
            ->orderBy('id')
            ->each(function (AssetVersion $version) use (&$queued): void {
                $version->forceFill(['scan_status' => AssetScanStatus::Pending])->save();
                ScanAssetVersion::dispatch($version->getKey());
                $queued++;
            });

        $this->components->info("{$queued} files queued for scanning.");

        return self::SUCCESS;
    }
}
