<?php

namespace App\Console\Commands;

use App\Enums\Feature;
use App\Models\Organization;
use App\Services\Content\AssetRightsMonitor;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:asset-rights')]
#[Description('Alert about asset usage rights that expire soon or have expired')]
class CheckAssetRights extends Command
{
    public function handle(AssetRightsMonitor $monitor, Entitlements $entitlements): int
    {
        TenantContext::each(function (Organization $organization) use ($monitor, $entitlements): void {
            if (! $entitlements->allows(Feature::ContentStudio, $organization)) {
                return;
            }

            $result = $monitor->run();

            if ($result['expiring'] + $result['expired'] > 0) {
                $this->components->info("{$organization->name}: {$result['expiring']} expiring, {$result['expired']} expired.");
            }
        });

        return self::SUCCESS;
    }
}
