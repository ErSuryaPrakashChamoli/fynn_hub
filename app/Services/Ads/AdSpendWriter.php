<?php

namespace App\Services\Ads;

use App\Enums\AdDataSource;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stores spend read from an export or the API. Every campaign day the
 * figures cover is replaced as a whole: its earlier rows go, whether they
 * were per campaign, ad set or ad, so changing how detailed the figures
 * are never counts spend twice.
 */
class AdSpendWriter
{
    /**
     * @param  list<array{date: string, campaign_key: string, campaign_id: ?string, campaign_name: ?string, adset_key: string, adset_name: ?string, ad_key: string, ad_name: ?string, spend: float, impressions: int, clicks: int, leads: int}>  $rows
     * @return int campaign days stored
     */
    public function replace(AdAccount $account, array $rows, AdDataSource $source, ?int $importId = null): int
    {
        $campaignDays = [];

        foreach ($rows as $row) {
            $campaignDays[$row['date']][$row['campaign_key']] = true;
        }

        DB::transaction(function () use ($account, $rows, $source, $importId, $campaignDays): void {
            foreach ($campaignDays as $date => $campaignKeys) {
                foreach (array_chunk(array_keys($campaignKeys), 500) as $chunk) {
                    AdSpendSnapshot::query()
                        ->where('ad_account_id', $account->getKey())
                        ->whereDate('date', $date)
                        ->whereIn('campaign_key', $chunk)
                        ->delete();
                }
            }

            foreach ($rows as $row) {
                AdSpendSnapshot::query()->create([
                    'workspace_id' => $account->workspace_id,
                    'ad_account_id' => $account->getKey(),
                    'date' => CarbonImmutable::parse($row['date']),
                    'campaign_key' => $row['campaign_key'],
                    'campaign_id' => $row['campaign_id'],
                    'campaign_name' => $row['campaign_name'],
                    'adset_key' => $row['adset_key'],
                    'adset_name' => $row['adset_name'],
                    'ad_key' => $row['ad_key'],
                    'ad_name' => $row['ad_name'],
                    'spend' => round($row['spend'], 2),
                    'impressions' => $row['impressions'],
                    'clicks' => $row['clicks'],
                    'reported_leads' => $row['leads'],
                    'currency' => $account->currency,
                    'source' => $source,
                    'ad_spend_import_id' => $importId,
                    'fetched_at' => now(),
                ]);
            }
        });

        return array_sum(array_map(count(...), $campaignDays));
    }
}
