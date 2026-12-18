<?php

namespace App\Services\Ads;

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Enums\AlertSeverity;
use App\Models\AdAccount;
use App\Models\AdPlatformConnection;
use App\Services\LinkedIn\LinkedInApi;
use App\Services\LinkedIn\LinkedInOAuth;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\RemoteResponse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Reads a LinkedIn ad account's daily figures per campaign through the
 * Marketing API's ad analytics (`pivot=CAMPAIGN`, daily) as a connected
 * LinkedIn member with a role on the account, and the campaigns' names.
 * LinkedIn counts days in UTC and returns at most 15,000 rows without
 * paging. Cost is in the account's currency, and an account set up in
 * another currency is refused. Lead Gen Form leads (`oneClickLeads`) are
 * kept as the platform's reported leads. Rows are per campaign, the level
 * LinkedIn's exports are imported at, so ad set and ad stay empty.
 */
class LinkedInAdsSpendSync implements SpendSync
{
    /**
     * Rows LinkedIn returns at most for one request.
     */
    public const int MaxRows = 15_000;

    /**
     * Campaigns whose names are asked for in one request.
     */
    private const int NamesPerRequest = 100;

    public function __construct(private LinkedInApi $api, private AlertManager $alerts, private AdSpendWriter $writer) {}

    public function sync(AdAccount $account, CarbonImmutable $since, CarbonImmutable $until): ?int
    {
        $connection = $account->adPlatformConnection;
        $accountId = (string) $account->external_id;

        if ($account->source !== AdDataSource::LinkedInApi || ! $connection instanceof AdPlatformConnection || $connection->platform !== AdPlatform::LinkedIn || preg_match('/^\d{1,19}$/', $accountId) !== 1) {
            return $this->failed($account, 'Choose a connected LinkedIn member and enter the ad account ID.');
        }

        try {
            $details = $this->api->get($connection, 'linkedin_ad_account', LinkedInApi::url("adAccounts/{$accountId}"));

            if (! $details->successful()) {
                return $this->failed($account, $this->reason($details, $connection, $accountId));
            }

            $currency = $details->get('currency');

            if (is_string($currency) && strtoupper($currency) !== strtoupper($account->currency)) {
                return $this->failed($account, "LinkedIn reports this account in {$currency}, but it is set up in {$account->currency}.");
            }

            $analytics = $this->api->get($connection, 'linkedin_ad_analytics', LinkedInApi::url('adAnalytics?'.implode('&', [
                'q=analytics',
                'pivot=CAMPAIGN',
                'timeGranularity=DAILY',
                'dateRange=(start:'.self::date($since).',end:'.self::date($until).')',
                'accounts=List(urn%3Ali%3AsponsoredAccount%3A'.$accountId.')',
                'fields=dateRange,pivotValues,costInLocalCurrency,impressions,clicks,oneClickLeads',
            ])));

            if (! $analytics->successful()) {
                return $this->failed($account, $this->reason($analytics, $connection, $accountId));
            }

            $rows = array_values(array_filter((array) $analytics->get('elements', []), is_array(...)));

            if (count($rows) >= self::MaxRows) {
                return $this->failed($account, 'LinkedIn has more figures for these days than one request returns. Read fewer days at a time.');
            }

            $figures = $this->figures($rows);
            $names = $this->campaignNames($connection, $accountId, array_values(array_unique(array_column($figures, 'campaign_key'))));
        } catch (AdPlatformException $exception) {
            return $this->failed($account, $exception->getMessage());
        }

        $stored = $this->writer->replace($account, array_map(fn (array $figure): array => [...$figure, 'campaign_name' => $names[$figure['campaign_key']] ?? null], $figures), AdDataSource::LinkedInApi);

        $account->forceFill(['last_synced_at' => now(), 'last_sync_error' => null])->save();
        $this->alerts->resolve($account->syncAlertKey(), 'Spend read again');

        return $stored;
    }

    /**
     * An ad account ID as LinkedIn uses it: the number, also when given as
     * its URN (`urn:li:sponsoredAccount:508123456`).
     */
    public static function accountId(?string $value): string
    {
        $value = trim((string) $value);

        return preg_match('/^(?:urn:li:sponsoredAccount:)?(\d{1,19})$/', $value, $match) === 1 ? $match[1] : '';
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{date: string, campaign_key: string, campaign_id: string, adset_key: string, adset_name: null, ad_key: string, ad_name: null, spend: float, impressions: int, clicks: int, leads: int}>
     */
    private function figures(array $rows): array
    {
        $figures = [];

        foreach ($rows as $row) {
            $campaign = data_get($row, 'pivotValues.0');
            $year = data_get($row, 'dateRange.start.year');
            $month = data_get($row, 'dateRange.start.month');
            $day = data_get($row, 'dateRange.start.day');

            if (! is_string($campaign) || preg_match('/^urn:li:sponsoredCampaign:(\d{1,19})$/', $campaign, $match) !== 1
                || ! is_int($year) || ! is_int($month) || ! is_int($day) || ! checkdate($month, $day, $year)) {
                continue;
            }

            $figures[] = [
                'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
                'campaign_key' => $match[1],
                'campaign_id' => $match[1],
                'adset_key' => '',
                'adset_name' => null,
                'ad_key' => '',
                'ad_name' => null,
                'spend' => (float) data_get($row, 'costInLocalCurrency', 0),
                'impressions' => (int) data_get($row, 'impressions', 0),
                'clicks' => (int) data_get($row, 'clicks', 0),
                'leads' => (int) data_get($row, 'oneClickLeads', 0),
            ];
        }

        return $figures;
    }

    /**
     * The campaigns' names, as ID => name. Names are a convenience: when
     * LinkedIn does not give them, the figures are kept under the IDs.
     *
     * @param  list<string>  $campaignIds
     * @return array<string, string>
     *
     * @throws AdPlatformException
     */
    private function campaignNames(AdPlatformConnection $connection, string $accountId, array $campaignIds): array
    {
        $names = [];

        foreach (array_chunk($campaignIds, self::NamesPerRequest) as $chunk) {
            $response = $this->api->get($connection, 'linkedin_ad_campaigns', LinkedInApi::url("adAccounts/{$accountId}/adCampaigns?ids=List(".implode(',', $chunk).')'));

            foreach ((array) $response->get('results', []) as $id => $campaign) {
                $name = data_get($campaign, 'name');

                if (is_string($name) && trim($name) !== '') {
                    $names[(string) $id] = mb_substr(trim($name), 0, 255);
                }
            }
        }

        return $names;
    }

    private function reason(RemoteResponse $response, AdPlatformConnection $connection, string $accountId): string
    {
        $code = $response->get('code');
        $message = $response->get('message');
        $described = Str::limit(match (true) {
            is_string($code) && is_string($message) => "{$code}: {$message}",
            is_string($message) && $message !== '' => $message,
            default => (string) ($response->error ?? 'no reason given'),
        }, 300);

        return match (true) {
            LinkedInOAuth::isTemporary($response) => "LinkedIn could not answer now ({$described}). It is read again at the next sync.",
            $response->status === 401 => "LinkedIn refused the sign-in of {$connection->label()} ({$described}). Connect them again under Integrations → Ad platform accounts.",
            $response->status === 403 => "LinkedIn refused {$connection->label()} access to ad account {$accountId} ({$described}). The member needs a role on the ad account (Viewer is enough), and while FLI's LinkedIn app is in LinkedIn's development tier the ad account must also be added to the app.",
            $described === $response->error => $described,
            default => "LinkedIn answered {$response->status}: {$described}",
        };
    }

    /**
     * A day in Rest.li's date syntax, such as `(year:2026,month:12,day:1)`.
     */
    private static function date(CarbonImmutable $day): string
    {
        return "(year:{$day->year},month:{$day->month},day:{$day->day})";
    }

    private function failed(AdAccount $account, string $error): ?int
    {
        $account->forceFill(['last_sync_error' => mb_substr($error, 0, 1000)])->save();
        $this->alerts->raise($account->syncAlertKey(), AlertSeverity::Warning, "Spend of \"{$account->name}\" could not be read from LinkedIn", $error, context: ['ad_account_id' => $account->getKey()]);

        return null;
    }
}
