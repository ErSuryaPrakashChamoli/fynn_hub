<?php

namespace App\Services\Ads;

use App\Enums\AdDataSource;
use App\Models\AdAccount;
use Carbon\CarbonImmutable;

/**
 * Reads an ad account's spend through the API its source names.
 */
class AdSpendSyncs
{
    /**
     * @return int|null campaign days stored, or null when the sync failed
     *                  or the account is not read through an API
     */
    public function sync(AdAccount $account, CarbonImmutable $since, CarbonImmutable $until): ?int
    {
        $sync = $this->for($account->source);

        return $sync?->sync($account, $since, $until);
    }

    public function for(AdDataSource $source): ?SpendSync
    {
        return match ($source) {
            AdDataSource::MetaApi => app(MetaAdsInsightsSync::class),
            AdDataSource::GoogleAdsApi => app(GoogleAdsSpendSync::class),
            AdDataSource::LinkedInApi => app(LinkedInAdsSpendSync::class),
            AdDataSource::MicrosoftApi => app(MicrosoftAdsSpendSync::class),
            AdDataSource::Import => null,
        };
    }
}
