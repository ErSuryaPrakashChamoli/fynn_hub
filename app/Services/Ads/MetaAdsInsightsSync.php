<?php

namespace App\Services\Ads;

use App\Enums\AdDataSource;
use App\Enums\AlertSeverity;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Services\Meta\MetaGraphClient;
use App\Services\Monitoring\AlertManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reads an ad account's daily campaign figures from the Meta Marketing API
 * with the connected Meta Business token (needs ads_read). Days already
 * stored are replaced, so re-reading the last days picks up Meta's late
 * corrections. A failure keeps what was stored and raises an alert.
 */
class MetaAdsInsightsSync
{
    /**
     * Meta action types counted as leads.
     *
     * @var list<string>
     */
    public const array LeadActions = ['lead', 'onsite_conversion.lead_grouped', 'offsite_conversion.fb_pixel_lead'];

    public function __construct(private MetaGraphClient $graph, private AlertManager $alerts) {}

    /**
     * @return int|null campaign days stored, or null when the sync failed
     */
    public function sync(AdAccount $account, CarbonImmutable $since, CarbonImmutable $until): ?int
    {
        $token = $account->metaConnection?->is_active === false ? null : $account->metaConnection?->access_token;

        if ($account->source !== AdDataSource::MetaApi || blank($token) || blank($account->external_id)) {
            return $this->failed($account, 'Connect a Meta Business token with ads_read and enter the ad account ID.');
        }

        $accountId = 'act_'.preg_replace('/\D/', '', (string) $account->external_id);
        $rows = [];
        $after = null;

        for ($page = 0; $page < 50; $page++) {
            $response = $this->graph->adInsights($accountId, $since->toDateString(), $until->toDateString(), (string) $token, $after);

            if (! $response->successful()) {
                return $this->failed($account, $response->error ?? 'Meta did not answer.');
            }

            $currency = $response->get('data.0.account_currency');

            if (is_string($currency) && strtoupper($currency) !== strtoupper($account->currency)) {
                return $this->failed($account, "Meta reports this account in {$currency}, but it is set up in {$account->currency}.");
            }

            array_push($rows, ...(array) $response->get('data', []));
            $after = $response->get('paging.next') === null ? null : $response->get('paging.cursors.after');

            if (! is_string($after)) {
                break;
            }
        }

        $stored = DB::transaction(function () use ($account, $rows): int {
            $stored = 0;

            foreach ($rows as $row) {
                $key = AdSpendSnapshot::campaignKey($row['campaign_id'] ?? null, $row['campaign_name'] ?? null);

                if ($key === null || ! is_string($row['date_start'] ?? null)) {
                    continue;
                }

                AdSpendSnapshot::query()->updateOrCreate(
                    ['ad_account_id' => $account->getKey(), 'date' => CarbonImmutable::parse($row['date_start']), 'campaign_key' => $key],
                    [
                        'workspace_id' => $account->workspace_id,
                        'campaign_id' => $row['campaign_id'] ?? null,
                        'campaign_name' => isset($row['campaign_name']) ? mb_substr((string) $row['campaign_name'], 0, 255) : null,
                        'spend' => round((float) ($row['spend'] ?? 0), 2),
                        'impressions' => (int) ($row['impressions'] ?? 0),
                        'clicks' => (int) ($row['clicks'] ?? 0),
                        'reported_leads' => $this->leads((array) ($row['actions'] ?? [])),
                        'currency' => $account->currency,
                        'source' => AdDataSource::MetaApi,
                        'ad_spend_import_id' => null,
                        'fetched_at' => now(),
                    ],
                );
                $stored++;
            }

            return $stored;
        });

        $account->forceFill(['last_synced_at' => now(), 'last_sync_error' => null])->save();
        $this->alerts->resolve(self::alertKey($account), 'Spend read again');

        return $stored;
    }

    public static function alertKey(AdAccount $account): string
    {
        return 'ad_account.sync.'.$account->getKey();
    }

    /**
     * @param  array<int, mixed>  $actions
     */
    private function leads(array $actions): int
    {
        $counts = collect($actions)
            ->filter(fn (mixed $action): bool => is_array($action) && in_array($action['action_type'] ?? null, self::LeadActions, true))
            ->mapWithKeys(fn (array $action): array => [$action['action_type'] => (int) ($action['value'] ?? 0)]);

        return (int) ($counts['lead'] ?? $counts->max() ?? 0);
    }

    private function failed(AdAccount $account, string $error): ?int
    {
        $account->forceFill(['last_sync_error' => mb_substr($error, 0, 1000)])->save();
        $this->alerts->raise(self::alertKey($account), AlertSeverity::Warning, "Spend of \"{$account->name}\" could not be read from Meta", $error, context: ['ad_account_id' => $account->getKey()]);

        return null;
    }
}
