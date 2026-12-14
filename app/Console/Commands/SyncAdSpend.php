<?php

namespace App\Console\Commands;

use App\Enums\AdDataSource;
use App\Enums\Feature;
use App\Models\AdAccount;
use App\Models\Organization;
use App\Services\Ads\MetaAdsInsightsSync;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:ads-sync {--days=7 : How many past days to read again}')]
#[Description('Read the daily campaign spend of ad accounts connected through the Meta Marketing API')]
class SyncAdSpend extends Command
{
    public function handle(MetaAdsInsightsSync $sync, Entitlements $entitlements): int
    {
        $days = max(1, min(90, (int) $this->option('days')));

        TenantContext::each(function (Organization $organization) use ($sync, $entitlements, $days): void {
            if (! $entitlements->allows(Feature::PaidAds, $organization)) {
                return;
            }

            $until = CarbonImmutable::now($organization->timezone ?? (string) config('app.timezone'))->startOfDay();

            AdAccount::query()->where('source', AdDataSource::MetaApi)->where('is_active', true)->each(function (AdAccount $account) use ($sync, $until, $days): void {
                $stored = $sync->sync($account, $until->subDays($days - 1), $until);

                $stored === null
                    ? $this->components->warn("{$account->name}: {$account->last_sync_error}")
                    : $this->components->info("{$account->name}: {$stored} campaign days.");
            });
        });

        return self::SUCCESS;
    }
}
