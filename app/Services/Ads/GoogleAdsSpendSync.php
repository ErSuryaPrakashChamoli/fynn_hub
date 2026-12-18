<?php

namespace App\Services\Ads;

use App\Enums\AdDataSource;
use App\Enums\AlertSeverity;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\GoogleConnection;
use App\Services\Google\GoogleApi;
use App\Services\Google\GoogleOAuthException;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\RemoteResponse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Reads a Google Ads account's daily figures per ad, with its ad group and
 * campaign, through the Google Ads API (a GAQL search over `ad_group_ad`)
 * as a connected Google account with Google Ads access, directly or
 * through the manager account `login_customer_id`. Google reports days in
 * the account's time zone and cost in micros of its currency; an account
 * set up in another currency is refused. Google's Conversions column (the
 * conversion actions the account counts as primary) is kept as the
 * platform's reported leads.
 */
class GoogleAdsSpendSync implements SpendSync
{
    /**
     * Pages of results (10,000 rows each) one sync reads at most.
     */
    public const int MaxPages = 10;

    /**
     * Google Ads error codes meaning FLI's Google Cloud project may not use
     * the API on live accounts yet.
     *
     * @var list<string>
     */
    private const array ProjectNotApproved = ['CLOUD_PROJECT_NOT_APPROVED_FOR_PRODUCTION', 'DEVELOPER_TOKEN_NOT_APPROVED', 'DEVELOPER_TOKEN_PROHIBITED'];

    public function __construct(private GoogleApi $google, private AlertManager $alerts, private AdSpendWriter $writer) {}

    public function sync(AdAccount $account, CarbonImmutable $since, CarbonImmutable $until): ?int
    {
        $connection = $account->googleConnection;
        $customerId = self::digits($account->external_id);

        if ($account->source !== AdDataSource::GoogleAdsApi || ! $connection instanceof GoogleConnection || strlen($customerId) !== 10) {
            return $this->failed($account, 'Choose a Google account connected with Google Ads access and enter the 10-digit customer ID.');
        }

        try {
            $customer = $this->search($account, $connection, $customerId, 'SELECT customer.currency_code FROM customer', null);

            if (! $customer->successful()) {
                return $this->failed($account, $this->reason($customer, $connection, $customerId));
            }

            $currency = $customer->get('results.0.customer.currencyCode');

            if (is_string($currency) && strtoupper($currency) !== strtoupper($account->currency)) {
                return $this->failed($account, "Google Ads reports this account in {$currency}, but it is set up in {$account->currency}.");
            }

            $query = 'SELECT segments.date, campaign.id, campaign.name, ad_group.id, ad_group.name, ad_group_ad.ad.id, ad_group_ad.ad.name, '
                .'metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions FROM ad_group_ad '
                ."WHERE segments.date BETWEEN '{$since->toDateString()}' AND '{$until->toDateString()}'";
            $rows = [];
            $pageToken = null;

            for ($page = 1; ; $page++) {
                $response = $this->search($account, $connection, $customerId, $query, $pageToken);

                if (! $response->successful()) {
                    return $this->failed($account, $this->reason($response, $connection, $customerId));
                }

                array_push($rows, ...array_filter((array) $response->get('results', []), is_array(...)));
                $pageToken = $response->get('nextPageToken');

                if (! is_string($pageToken) || $pageToken === '') {
                    break;
                }

                if ($page >= self::MaxPages) {
                    return $this->failed($account, 'Google Ads has more figures for these days than one sync reads. Read fewer days at a time.');
                }
            }
        } catch (GoogleOAuthException $exception) {
            return $this->failed($account, $exception->getMessage());
        }

        $stored = $this->writer->replace($account, $this->figures($rows), AdDataSource::GoogleAdsApi);

        $account->forceFill(['last_synced_at' => now(), 'last_sync_error' => null])->save();
        $this->alerts->resolve($account->syncAlertKey(), 'Spend read again');

        return $stored;
    }

    /**
     * A customer ID without its hyphens, as Google Ads takes it.
     */
    public static function digits(?string $customerId): string
    {
        return (string) preg_replace('/\D/', '', (string) $customerId);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{date: string, campaign_key: string, campaign_id: ?string, campaign_name: ?string, adset_key: string, adset_name: ?string, ad_key: string, ad_name: ?string, spend: float, impressions: int, clicks: int, leads: int}>
     */
    private function figures(array $rows): array
    {
        $figures = [];

        foreach ($rows as $row) {
            $date = data_get($row, 'segments.date');
            $campaignId = self::text(data_get($row, 'campaign.id'), 100);
            $campaignName = self::text(data_get($row, 'campaign.name'), 255);
            $key = AdSpendSnapshot::campaignKey($campaignId, $campaignName);

            if ($key === null || ! is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
                continue;
            }

            $adGroupName = self::text(data_get($row, 'adGroup.name'), 255);
            $adName = self::text(data_get($row, 'adGroupAd.ad.name'), 255);

            $figures[] = [
                'date' => $date,
                'campaign_key' => $key,
                'campaign_id' => $campaignId,
                'campaign_name' => $campaignName,
                'adset_key' => AdSpendSnapshot::campaignKey(self::text(data_get($row, 'adGroup.id'), 100), $adGroupName) ?? '',
                'adset_name' => $adGroupName,
                'ad_key' => AdSpendSnapshot::campaignKey(self::text(data_get($row, 'adGroupAd.ad.id'), 100), $adName) ?? '',
                'ad_name' => $adName,
                'spend' => (int) data_get($row, 'metrics.costMicros', 0) / 1_000_000,
                'impressions' => (int) data_get($row, 'metrics.impressions', 0),
                'clicks' => (int) data_get($row, 'metrics.clicks', 0),
                'leads' => (int) round((float) data_get($row, 'metrics.conversions', 0)),
            ];
        }

        return $figures;
    }

    /**
     * @throws GoogleOAuthException
     */
    private function search(AdAccount $account, GoogleConnection $connection, string $customerId, string $query, ?string $pageToken): RemoteResponse
    {
        $loginCustomerId = self::digits($account->login_customer_id);

        return $this->google->post(
            $connection,
            GoogleConnection::AdsScope,
            'google_ads_search',
            rtrim((string) config('fynnhub.google.ads_url'), '/')."/customers/{$customerId}/googleAds:search",
            $pageToken === null ? ['query' => $query] : ['query' => $query, 'pageToken' => $pageToken],
            $loginCustomerId === '' ? [] : ['login-customer-id' => $loginCustomerId],
        );
    }

    private function reason(RemoteResponse $response, GoogleConnection $connection, string $customerId): string
    {
        [$category, $code, $message] = self::failure($response);
        $described = $code === null ? $message : "{$code}: {$message}";
        $customer = substr($customerId, 0, 3).'-'.substr($customerId, 3, 3).'-'.substr($customerId, 6);

        return match (true) {
            in_array($code, self::ProjectNotApproved, true) => "Google has not approved FLI's Google Cloud project for the Google Ads API on live accounts yet ({$described}). The owner applies for it in the Google Cloud console (O-07).",
            GoogleApi::isTemporary($response) || $category === 'quotaError' => "Google Ads could not answer now ({$described}). It is read again at the next sync.",
            in_array($response->status, [401, 403], true) => "Google Ads refused {$connection->label()} access to customer {$customer} ({$described}). The Google account needs access to it, directly or through the manager account entered.",
            default => "Google Ads answered {$response->status}: {$described}",
        };
    }

    /**
     * The first Google Ads error of a refusal: its category (such as
     * `authorizationError`), its code and its message. Google's documented
     * REST example puts `details` at the top level, its other APIs under
     * `error`; both are read.
     *
     * @return array{0: ?string, 1: ?string, 2: string}
     */
    private static function failure(RemoteResponse $response): array
    {
        $error = $response->get('error');
        $error = is_array($error) ? $error : (array) $response->json;

        foreach ((array) ($error['details'] ?? []) as $detail) {
            $first = data_get($detail, 'errors.0');
            $errorCode = is_array($first) ? (array) ($first['errorCode'] ?? []) : [];
            $category = array_key_first($errorCode);

            if (is_string($category) && is_string($errorCode[$category])) {
                return [$category, $errorCode[$category], Str::limit(is_string($first['message'] ?? null) ? $first['message'] : 'no message', 300)];
            }
        }

        $message = $error['message'] ?? null;

        return [null, null, Str::limit(is_string($message) && $message !== '' ? $message : (string) ($response->error ?? 'no reason given'), 300)];
    }

    private static function text(mixed $value, int $length): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $length) : null;
    }

    private function failed(AdAccount $account, string $error): ?int
    {
        $account->forceFill(['last_sync_error' => mb_substr($error, 0, 1000)])->save();
        $this->alerts->raise($account->syncAlertKey(), AlertSeverity::Warning, "Spend of \"{$account->name}\" could not be read from Google Ads", $error, context: ['ad_account_id' => $account->getKey()]);

        return null;
    }
}
