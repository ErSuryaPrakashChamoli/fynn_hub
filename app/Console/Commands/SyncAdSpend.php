<?php

namespace App\Console\Commands;

use App\Enums\AdDataSource;
use App\Enums\Feature;
use App\Models\AdAccount;
use App\Models\Organization;
use App\Services\Ads\AdSpendSyncs;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('fynnhub:ads-sync {--days=7 : How many past days to read again}')]
#[Description('Read the daily spend per ad of ad accounts read through their platform\'s API (Meta Marketing API, Google Ads API, LinkedIn Marketing API, Microsoft Advertising API)')]
class SyncAdSpend extends Command
{
    public function handle(AdSpendSyncs $syncs, Entitlements $entitlements): int
    {
        $days = max(1, min(90, (int) $this->option('days')));

        TenantContext::each(function (Organization $organization) use ($syncs, $entitlements, $days): void {
            if (! $entitlements->allows(Feature::PaidAds, $organization)) {
                return;
            }

            $until = CarbonImmutable::now($organization->timezone ?? (string) config('app.timezone'))->startOfDay();

            $apiSources = array_values(array_filter(AdDataSource::cases(), fn (AdDataSource $source): bool => $source->isApi()));

            AdAccount::query()->whereIn('source', $apiSources)->where('is_active', true)->orderBy('id')->each(function (AdAccount $account) use ($syncs, $until, $days): void {
                $stored = $syncs->sync($account, $until->subDays($days - 1), $until);

                $stored === null
                    ? $this->components->warn("{$account->name}: {$account->last_sync_error}")
                    : $this->components->info("{$account->name}: {$stored} campaign days.");
            });
        });

        return self::SUCCESS;
    }
}
