<?php

namespace App\Services\Ads;

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Enums\AlertSeverity;
use App\Models\AdAccount;
use App\Models\AdPlatformConnection;
use App\Models\AdSpendSnapshot;
use App\Services\Microsoft\MicrosoftAdsApi;
use App\Services\Microsoft\MicrosoftAdsOAuth;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\RemoteResponse;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Sleep;
use ZipArchive;

/**
 * Reads a Microsoft Advertising account's daily figures per ad through the
 * Reporting service as a connected user who can see the account: the
 * account is found among the user's accounts (for its customer and
 * currency), an ad performance report with daily rows is requested, its
 * status is asked for until it is ready, and the zipped CSV is read. Spend
 * is in the account's currency, and an account set up in another currency
 * is refused. Qualified conversions are kept as the platform's reported
 * leads. A report not ready within about a minute is read at the next
 * sync.
 */
class MicrosoftAdsSpendSync implements SpendSync
{
    /**
     * Seconds between two questions about the report's status.
     */
    public const int PollSeconds = 5;

    /**
     * Questions about the report's status before giving up until the next
     * sync.
     */
    public const int MaxPolls = 12;

    /**
     * Accounts asked for at once when looking for the account.
     */
    public const int AccountsPerPage = 1000;

    /**
     * Pages of the user's accounts looked through at most.
     */
    private const int MaxAccountPages = 10;

    /**
     * Bytes of an unzipped report FLI reads at most.
     */
    private const int MaxReportBytes = 100_000_000;

    /**
     * The report's columns, in order.
     */
    private const array Columns = ['TimePeriod', 'AccountId', 'CampaignId', 'CampaignName', 'AdGroupId', 'AdGroupName', 'AdId', 'AdTitle', 'Spend', 'Impressions', 'Clicks', 'ConversionsQualified'];

    /**
     * Microsoft's report time zone for an organization's time zone. It
     * only sets which day is "today" for the report request; for other
     * time zones the report is asked for in Pacific time, Microsoft's
     * default, and never past that day.
     */
    private const array ReportTimeZones = [
        'Asia/Kolkata' => 'ChennaiKolkataMumbaiNewDelhi',
        'Asia/Calcutta' => 'ChennaiKolkataMumbaiNewDelhi',
        'Asia/Colombo' => 'SriJayawardenepura',
        'Asia/Kathmandu' => 'Kathmandu',
        'Asia/Dhaka' => 'AstanaDhaka',
        'Asia/Karachi' => 'IslandamabadKarachiTashkent',
        'Asia/Dubai' => 'AbuDhabiMuscat',
        'Asia/Riyadh' => 'KuwaitRiyadh',
        'Asia/Singapore' => 'KualaLumpurSingapore',
        'Asia/Kuala_Lumpur' => 'KualaLumpurSingapore',
        'Asia/Bangkok' => 'BangkokHanoiJakarta',
        'Asia/Jakarta' => 'BangkokHanoiJakarta',
        'Asia/Hong_Kong' => 'BeijingChongqingHongKongUrumqi',
        'Asia/Shanghai' => 'BeijingChongqingHongKongUrumqi',
        'Asia/Tokyo' => 'OsakaSapporoTokyo',
        'Australia/Sydney' => 'CanberraMelbourneSydney',
        'Australia/Melbourne' => 'CanberraMelbourneSydney',
        'Europe/London' => 'GreenwichMeanTimeDublinEdinburghLisbonLondon',
        'UTC' => 'GreenwichMeanTimeDublinEdinburghLisbonLondon',
        'Europe/Paris' => 'BrusselsCopenhagenMadridParis',
        'Europe/Berlin' => 'AmsterdamBerlinBernRomeStockholmVienna',
        'America/New_York' => 'EasternTimeUSCanada',
        'America/Chicago' => 'CentralTimeUSCanada',
        'America/Denver' => 'MountainTimeUSCanada',
        'America/Los_Angeles' => 'PacificTimeUSCanadaTijuana',
    ];

    public function __construct(private MicrosoftAdsApi $api, private AlertManager $alerts, private AdSpendWriter $writer) {}

    public function sync(AdAccount $account, CarbonImmutable $since, CarbonImmutable $until): ?int
    {
        $connection = $account->adPlatformConnection;
        $accountId = (string) $account->external_id;

        if ($account->source !== AdDataSource::MicrosoftApi || ! $connection instanceof AdPlatformConnection || $connection->platform !== AdPlatform::Microsoft || preg_match('/^\d{1,19}$/', $accountId) !== 1) {
            return $this->failed($account, 'Choose a connected Microsoft Advertising user and enter the account ID.');
        }

        try {
            $found = $this->account($connection, $accountId);

            if (is_string($found)) {
                return $this->failed($account, $found);
            }

            if (is_string($found['currency']) && strtoupper($found['currency']) !== strtoupper($account->currency)) {
                return $this->failed($account, "Microsoft Advertising reports this account in {$found['currency']}, but it is set up in {$account->currency}.");
            }

            $headers = ['CustomerId' => $found['customer_id'], 'CustomerAccountId' => $accountId];
            [$timeZone, $lastDay] = self::reportTime($until->toDateString());
            $firstDay = min($since->toDateString(), $lastDay);
            $submitted = $this->api->post($connection, 'microsoft_report_submit', MicrosoftAdsApi::url('reporting_url', 'GenerateReport/Submit'), [
                'ReportRequest' => [
                    'Type' => 'AdPerformanceReportRequest',
                    'ReportName' => 'FLI spend '.$accountId,
                    'Format' => 'Csv',
                    'FormatVersion' => '2.0',
                    'ExcludeColumnHeaders' => false,
                    'ExcludeReportHeader' => true,
                    'ExcludeReportFooter' => true,
                    'ReturnOnlyCompleteData' => false,
                    'Aggregation' => 'Daily',
                    'Columns' => self::Columns,
                    'Scope' => ['AccountIds' => [$accountId]],
                    'Time' => [
                        'CustomDateRangeStart' => self::date($firstDay),
                        'CustomDateRangeEnd' => self::date($lastDay),
                        'ReportTimeZone' => $timeZone,
                    ],
                ],
            ], $headers);
            $requestId = $submitted->get('ReportRequestId');

            if (! $submitted->successful()) {
                return $this->failed($account, $this->reason($submitted, $connection, $accountId));
            }

            if (! is_string($requestId) || $requestId === '') {
                return $this->failed($account, 'Microsoft Advertising did not say which report it is preparing. It is asked for again at the next sync.');
            }

            $downloadUrl = $this->poll($connection, $requestId, $headers);

            if (is_array($downloadUrl)) {
                return $this->failed($account, $downloadUrl['error']);
            }

            $rows = $downloadUrl === null ? [] : $this->report($downloadUrl);

            if (is_string($rows)) {
                return $this->failed($account, $rows);
            }
        } catch (AdPlatformException $exception) {
            return $this->failed($account, $exception->getMessage());
        }

        $stored = $this->writer->replace($account, $this->figures($rows), AdDataSource::MicrosoftApi);

        $account->forceFill(['last_synced_at' => now(), 'last_sync_error' => null])->save();
        $this->alerts->resolve($account->syncAlertKey(), 'Spend read again');

        return $stored;
    }

    /**
     * An account ID as Microsoft Advertising uses it: the number in the
     * `aid=` part of its address, not the account number (F123ABCD).
     */
    public static function accountId(?string $value): string
    {
        $value = trim((string) $value);

        return preg_match('/^\d{1,19}$/', $value) === 1 ? $value : '';
    }

    /**
     * The account among those the user can see: its customer, sent as the
     * CustomerId header of report requests, and its currency; or why it
     * was not found.
     *
     * @return array{customer_id: string, currency: ?string}|string
     *
     * @throws AdPlatformException
     */
    private function account(AdPlatformConnection $connection, string $accountId): array|string
    {
        for ($page = 0; $page < self::MaxAccountPages; $page++) {
            $response = $this->api->post($connection, 'microsoft_accounts', MicrosoftAdsApi::url('customer_url', 'Accounts/Search'), [
                'Predicates' => [['Field' => 'UserId', 'Operator' => 'Equals', 'Value' => (string) $connection->external_user]],
                'Ordering' => null,
                'PageInfo' => ['Index' => $page, 'Size' => self::AccountsPerPage],
            ]);

            if (! $response->successful()) {
                return $this->reason($response, $connection, $accountId);
            }

            $accounts = array_values(array_filter((array) $response->get('Accounts', []), is_array(...)));

            foreach ($accounts as $found) {
                $customerId = $found['ParentCustomerId'] ?? null;

                if ((string) ($found['Id'] ?? '') === $accountId && (is_string($customerId) || is_int($customerId)) && preg_match('/^\d{1,19}$/', (string) $customerId) === 1) {
                    $currency = $found['CurrencyCode'] ?? null;

                    return ['customer_id' => (string) $customerId, 'currency' => is_string($currency) && $currency !== '' ? $currency : null];
                }
            }

            if (count($accounts) < self::AccountsPerPage) {
                break;
            }
        }

        return "Microsoft Advertising does not show {$connection->label()} the account {$accountId}. Check the account ID (the number in the aid= part of the Microsoft Advertising address, not the account number), and that the user has access to the account.";
    }

    /**
     * Asks for the report's status until it is ready: the address to
     * download it from, null when the report holds no rows, or why it
     * could not be had.
     *
     * @param  array<string, string>  $headers
     * @return string|array{error: string}|null
     *
     * @throws AdPlatformException
     */
    private function poll(AdPlatformConnection $connection, string $requestId, array $headers): string|array|null
    {
        for ($poll = 0; $poll < self::MaxPolls; $poll++) {
            Sleep::for(self::PollSeconds)->seconds();

            $response = $this->api->post($connection, 'microsoft_report_poll', MicrosoftAdsApi::url('reporting_url', 'GenerateReport/Poll'), ['ReportRequestId' => $requestId], $headers);

            if (! $response->successful()) {
                return ['error' => $this->reason($response, $connection, $headers['CustomerAccountId'])];
            }

            $status = $response->get('ReportRequestStatus.Status');

            if ($status === 'Pending') {
                continue;
            }

            if ($status !== 'Success') {
                return ['error' => 'Microsoft Advertising could not prepare the report (status '.(is_string($status) ? $status : 'not given').'). It is asked for again at the next sync.'];
            }

            $url = $response->get('ReportRequestStatus.ReportDownloadUrl');

            return is_string($url) && $url !== '' ? $url : null;
        }

        return ['error' => 'Microsoft Advertising had not finished the report after '.(self::PollSeconds * self::MaxPolls).' seconds. It is asked for again at the next sync.'];
    }

    /**
     * The report's rows, keyed by column name, or why it could not be
     * read.
     *
     * @return list<array<string, string>>|string
     */
    private function report(string $url): array|string
    {
        $zipped = $this->api->download($url);

        if ($zipped === null) {
            return 'Microsoft Advertising\'s report could not be downloaded. It is asked for again at the next sync.';
        }

        $csv = self::unzip($zipped);

        if ($csv === null) {
            return 'Microsoft Advertising sent a report FLI could not open.';
        }

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, str_starts_with($csv, "\u{FEFF}") ? substr($csv, 3) : $csv);
        rewind($handle);
        $header = fgetcsv($handle, escape: '');
        $columns = is_array($header) ? array_map(fn (?string $name): string => (string) $name, $header) : [];

        if (array_diff(['TimePeriod', 'CampaignId', 'Spend'], $columns) !== []) {
            fclose($handle);

            return 'Microsoft Advertising sent a report without the columns FLI asked for.';
        }

        $rows = [];

        while (($line = fgetcsv($handle, escape: '')) !== false) {
            if (count($line) === count($columns)) {
                $rows[] = array_combine($columns, array_map(fn (?string $value): string => trim((string) $value), $line));
            }
        }

        fclose($handle);

        return $rows;
    }

    /**
     * The CSV inside the report's ZIP file, or null when it is not one.
     */
    private static function unzip(string $zipped): ?string
    {
        $path = tempnam(sys_get_temp_dir(), 'fli-msads-');

        if ($path === false) {
            return null;
        }

        try {
            file_put_contents($path, $zipped);
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                return null;
            }

            $entry = $zip->numFiles === 1 ? $zip->statIndex(0) : false;
            $csv = is_array($entry) && $entry['size'] <= self::MaxReportBytes ? $zip->getFromIndex(0) : false;
            $zip->close();

            return is_string($csv) ? $csv : null;
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  list<array<string, string>>  $rows
     * @return list<array{date: string, campaign_key: string, campaign_id: ?string, campaign_name: ?string, adset_key: string, adset_name: ?string, ad_key: string, ad_name: ?string, spend: float, impressions: int, clicks: int, leads: int}>
     */
    private function figures(array $rows): array
    {
        $figures = [];

        foreach ($rows as $row) {
            $date = self::day($row['TimePeriod'] ?? '');
            $campaignId = self::text($row['CampaignId'] ?? null, 100);
            $campaignName = self::text($row['CampaignName'] ?? null, 255);
            $key = AdSpendSnapshot::campaignKey($campaignId, $campaignName);

            if ($key === null || $date === null) {
                continue;
            }

            $adGroupName = self::text($row['AdGroupName'] ?? null, 255);
            $adName = self::text($row['AdTitle'] ?? null, 255);

            $figures[] = [
                'date' => $date,
                'campaign_key' => $key,
                'campaign_id' => $campaignId,
                'campaign_name' => $campaignName,
                'adset_key' => AdSpendSnapshot::campaignKey(self::text($row['AdGroupId'] ?? null, 100), $adGroupName) ?? '',
                'adset_name' => $adGroupName,
                'ad_key' => AdSpendSnapshot::campaignKey(self::text($row['AdId'] ?? null, 100), $adName) ?? '',
                'ad_name' => $adName,
                'spend' => self::number($row['Spend'] ?? ''),
                'impressions' => (int) self::number($row['Impressions'] ?? ''),
                'clicks' => (int) self::number($row['Clicks'] ?? ''),
                'leads' => (int) round(self::number($row['ConversionsQualified'] ?? '')),
            ];
        }

        return $figures;
    }

    /**
     * Microsoft's report time zone for the organization, and the last day
     * (Y-m-d) the report can cover in it.
     *
     * @return array{0: string, 1: string}
     */
    private static function reportTime(string $until): array
    {
        $timeZone = self::ReportTimeZones[TenantContext::timezone()] ?? null;

        return $timeZone !== null
            ? [$timeZone, $until]
            : ['PacificTimeUSCanadaTijuana', min($until, CarbonImmutable::now('America/Los_Angeles')->toDateString())];
    }

    /**
     * A day (Y-m-d) as Microsoft's Date object.
     *
     * @return array{Day: int, Month: int, Year: int}
     */
    private static function date(string $day): array
    {
        [$year, $month, $date] = array_map(intval(...), explode('-', $day));

        return ['Day' => $date, 'Month' => $month, 'Year' => $year];
    }

    /**
     * A report day as Y-m-d: Microsoft writes 2026-12-01, and 12/1/2026 is
     * read too. Null when it is not a real day.
     */
    private static function day(string $value): ?string
    {
        $parts = match (true) {
            preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $match) === 1 => [(int) $match[1], (int) $match[2], (int) $match[3]],
            preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $value, $match) === 1 => [(int) $match[3], (int) $match[1], (int) $match[2]],
            default => null,
        };

        return $parts !== null && checkdate($parts[1], $parts[2], $parts[0]) ? sprintf('%04d-%02d-%02d', ...$parts) : null;
    }

    /**
     * A figure from the report: thousands separators and spaces left out,
     * anything else that is not a number read as 0 (Microsoft writes "--"
     * for none).
     */
    private static function number(string $value): float
    {
        $value = str_replace([',', ' ', "\u{00A0}"], '', $value);

        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * A name or ID from the report (already trimmed), at most the given
     * length; null when empty.
     */
    private static function text(?string $value, int $length): ?string
    {
        return $value !== null && $value !== '' ? mb_substr($value, 0, $length) : null;
    }

    private function reason(RemoteResponse $response, AdPlatformConnection $connection, string $accountId): string
    {
        $fault = MicrosoftAdsApi::fault($response);
        $described = MicrosoftAdsApi::describe($response);

        return match (true) {
            MicrosoftAdsOAuth::isTemporary($response) => "Microsoft Advertising could not answer now ({$described}). It is read again at the next sync.",
            $response->status === 401 || in_array($fault['code'], MicrosoftAdsApi::SignInCodes, true) => "Microsoft Advertising refused the sign-in of {$connection->label()} or FLI's developer token ({$described}). The next sync renews the sign-in; if this stays, connect the user again under Integrations → Ad platform accounts and check FLI's developer token.",
            $fault['code'] === 106 || $fault['name'] === 'ReportingServiceAccountNotAuthorized' || $response->status === 403 => "Microsoft Advertising refused {$connection->label()} access to account {$accountId} ({$described}). The user needs access to the account in Microsoft Advertising.",
            $described === $response->error => $described,
            default => "Microsoft Advertising answered {$response->status}: {$described}",
        };
    }

    private function failed(AdAccount $account, string $error): ?int
    {
        $account->forceFill(['last_sync_error' => mb_substr($error, 0, 1000)])->save();
        $this->alerts->raise($account->syncAlertKey(), AlertSeverity::Warning, "Spend of \"{$account->name}\" could not be read from Microsoft Advertising", $error, context: ['ad_account_id' => $account->getKey()]);

        return null;
    }
}
