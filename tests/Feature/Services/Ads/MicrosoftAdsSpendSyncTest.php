<?php

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Plan;
use App\Models\AdAccount;
use App\Models\AdPlatformConnection;
use App\Models\AdSpendSnapshot;
use App\Models\Alert;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Services\Ads\MicrosoftAdsSpendSync;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.microsoft_ads.client_id' => '00000000-0000-0000-0000-00000000f11a',
        'fynnhub.microsoft_ads.client_secret' => 'fli~test~client~secret',
        'fynnhub.microsoft_ads.developer_token' => 'FLI0DEV0TOKEN',
    ]);
    $this->connection = AdPlatformConnection::factory()->microsoft()->create(['name' => 'Priya (Microsoft)', 'external_user' => '151234567', 'access_token' => 'EwB-current', 'access_token_expires_at' => now()->addMinutes(30)]);
    $this->account = AdAccount::factory()->create([
        'platform' => AdPlatform::Microsoft,
        'name' => 'Acme Microsoft',
        'external_id' => '180123456',
        'source' => AdDataSource::MicrosoftApi,
        'ad_platform_connection_id' => $this->connection->id,
    ]);
    $this->sync = app(MicrosoftAdsSpendSync::class);
    $this->since = CarbonImmutable::parse('2026-12-01');
    $this->until = CarbonImmutable::parse('2026-12-02');
});

/**
 * A Microsoft Advertising refusal in the shape of its ApplicationFault.
 *
 * @return array<string, mixed>
 */
function microsoftAdsFault(int $code, string $errorCode, string $message): array
{
    return jsonFixture('microsoft/fault', ['CODE' => (string) $code, 'ERROR_CODE' => $errorCode, 'MESSAGE' => $message]);
}

/**
 * The report's status as Microsoft Advertising answers a poll; a ready
 * report has a download address unless it holds no rows.
 *
 * @return array<string, mixed>
 */
function microsoftReportStatus(string $status, ?string $url = 'https://bingadsappsstorageprod.blob.core.windows.net/download/30000001234567_0.zip?sv=2026-01-01&sig=SIGNATURE'): array
{
    return jsonFixture('microsoft/report_status', ['"STATUS"' => json_encode($status), '"DOWNLOAD_URL"' => json_encode($url)]);
}

/**
 * A ZIP file holding the given files, as Microsoft Advertising sends a
 * report.
 *
 * @param  array<string, string>  $files
 */
function microsoftAdsZip(array $files): string
{
    if ($files === []) {
        return "PK\x05\x06".str_repeat("\0", 18);
    }

    $path = (string) tempnam(sys_get_temp_dir(), 'fli-test-');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);

    foreach ($files as $name => $contents) {
        $zip->addFromString($name, $contents);
    }

    $zip->close();
    $zipped = (string) file_get_contents($path);
    unlink($path);

    return $zipped;
}

/**
 * The report's CSV from the fixture, or the fixture's header with the
 * given rows.
 *
 * @param  list<string>|null  $rows
 */
function microsoftAdsReportCsv(?array $rows = null): string
{
    $csv = (string) file_get_contents(__DIR__.'/../../../Fixtures/microsoft/report.csv');

    return $rows === null ? $csv : strtok($csv, "\n")."\n".implode("\n", $rows)."\n";
}

/**
 * Microsoft Advertising answers the account search, the report request,
 * its status and the download from the fixtures; any answer can be
 * replaced.
 *
 * @param  array<'accounts'|'submit'|'poll'|'download', mixed>  $answers
 */
function answerMicrosoftAds(array $answers = []): void
{
    $answers = [
        'accounts' => Http::response(jsonFixture('microsoft/accounts')),
        'submit' => Http::response(jsonFixture('microsoft/report_submitted')),
        'poll' => Http::response(microsoftReportStatus('Success')),
        'download' => Http::response(microsoftAdsZip(['30000001234567_0.csv' => microsoftAdsReportCsv()])),
        ...$answers,
    ];

    Http::fake([
        'clientcenter.api.bingads.microsoft.com/CustomerManagement/v13/Accounts/Search' => $answers['accounts'],
        'reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/Submit' => $answers['submit'],
        'reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/Poll' => $answers['poll'],
        'bingadsappsstorageprod.blob.core.windows.net/*' => $answers['download'],
    ]);
}

it('requests a daily report per ad for the account, waits until it is ready, and stores its figures', function () {
    answerMicrosoftAds();

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(3);

    expect(AdSpendSnapshot::query()->orderBy('date')->orderBy('campaign_key')->get()->map(fn (AdSpendSnapshot $snapshot): array => [
        $snapshot->date->toDateString(), $snapshot->campaign_key, $snapshot->campaign_id, $snapshot->campaign_name, $snapshot->adset_key, $snapshot->adset_name, $snapshot->ad_key, $snapshot->ad_name,
        $snapshot->spend, $snapshot->impressions, $snapshot->clicks, $snapshot->reported_leads, $snapshot->currency, $snapshot->source,
    ])->all())->toBe([
        ['2026-12-01', '412001', '412001', 'Home loan search', '1230001', 'Home loan, Pune', '8450001', 'Home loans from 8.4%', '1520.75', 4100, 62, 4, 'INR', AdDataSource::MicrosoftApi],
        ['2026-12-01', '412002', '412002', 'Brand', '1230002', 'Brand exact', '8450002', 'Acme Home Loans', '300.50', 900, 11, 0, 'INR', AdDataSource::MicrosoftApi],
        ['2026-12-02', '412001', '412001', 'Home loan search', '1230001', 'Home loan, Pune', '8450001', 'Home loans from 8.4%', '980.00', 2500, 40, 2, 'INR', AdDataSource::MicrosoftApi],
    ]);

    $sent = Http::recorded()->map(fn (array $pair): Request => $pair[0])->values();
    expect($sent->map(fn (Request $request): string => $request->method().' '.strtok($request->url(), '?'))->all())->toBe([
        'POST https://clientcenter.api.bingads.microsoft.com/CustomerManagement/v13/Accounts/Search',
        'POST https://reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/Submit',
        'POST https://reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/Poll',
        'GET https://bingadsappsstorageprod.blob.core.windows.net/download/30000001234567_0.zip',
    ])->and($sent[0]->data())->toBe(['Predicates' => [['Field' => 'UserId', 'Operator' => 'Equals', 'Value' => '151234567']], 'Ordering' => null, 'PageInfo' => ['Index' => 0, 'Size' => 1000]])
        ->and($sent[1]->data())->toBe(['ReportRequest' => [
            'Type' => 'AdPerformanceReportRequest',
            'ReportName' => 'FLI spend 180123456',
            'Format' => 'Csv',
            'FormatVersion' => '2.0',
            'ExcludeColumnHeaders' => false,
            'ExcludeReportHeader' => true,
            'ExcludeReportFooter' => true,
            'ReturnOnlyCompleteData' => false,
            'Aggregation' => 'Daily',
            'Columns' => ['TimePeriod', 'AccountId', 'CampaignId', 'CampaignName', 'AdGroupId', 'AdGroupName', 'AdId', 'AdTitle', 'Spend', 'Impressions', 'Clicks', 'ConversionsQualified'],
            'Scope' => ['AccountIds' => ['180123456']],
            'Time' => [
                'CustomDateRangeStart' => ['Day' => 1, 'Month' => 12, 'Year' => 2026],
                'CustomDateRangeEnd' => ['Day' => 2, 'Month' => 12, 'Year' => 2026],
                'ReportTimeZone' => 'ChennaiKolkataMumbaiNewDelhi',
            ],
        ]])
        ->and($sent[2]->data())->toBe(['ReportRequestId' => '30000001234567_0']);

    foreach ($sent->take(3) as $request) {
        expect($request->hasHeader('Authorization', 'Bearer EwB-current'))->toBeTrue()
            ->and($request->hasHeader('DeveloperToken', 'FLI0DEV0TOKEN'))->toBeTrue();
    }

    foreach ([$sent[1], $sent[2]] as $request) {
        expect($request->hasHeader('CustomerId', '259876543'))->toBeTrue()
            ->and($request->hasHeader('CustomerAccountId', '180123456'))->toBeTrue();
    }

    expect($sent[0]->hasHeader('CustomerId'))->toBeFalse()
        ->and($sent[0]->hasHeader('CustomerAccountId'))->toBeFalse()
        ->and($sent[3]->hasHeader('Authorization'))->toBeFalse()
        ->and($sent[3]->hasHeader('DeveloperToken'))->toBeFalse();
    Sleep::assertSleptTimes(1);
    Sleep::assertSequence([Sleep::for(5)->seconds()]);
    expect($this->account->fresh())->last_synced_at->toEqual(now())->last_sync_error->toBeNull()
        ->and(HttpCallLog::query()->orderBy('id')->get(['operation', 'url'])->map(fn (HttpCallLog $log): string => $log->operation.' '.$log->url)->all())->toBe([
            'microsoft_accounts https://clientcenter.api.bingads.microsoft.com/CustomerManagement/v13/Accounts/Search',
            'microsoft_report_submit https://reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/Submit',
            'microsoft_report_poll https://reporting.api.bingads.microsoft.com/Reporting/v13/GenerateReport/Poll',
            'microsoft_report_download https://bingadsappsstorageprod.blob.core.windows.net/download/30000001234567_0.zip',
        ]);
});

it('asks again every five seconds while the report is being prepared', function () {
    answerMicrosoftAds(['poll' => Http::sequence()
        ->push(microsoftReportStatus('Pending', null))
        ->push(microsoftReportStatus('Pending', null))
        ->push(microsoftReportStatus('Success'))]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(3);

    Sleep::assertSleptTimes(3);
    Http::assertSentCount(6);
});

it('gives up until the next sync when the report is not ready after a minute, keeping what was stored', function () {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '412001', 'spend' => 500, 'source' => AdDataSource::MicrosoftApi]);
    answerMicrosoftAds(['poll' => Http::response(microsoftReportStatus('Pending', null))]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Microsoft Advertising had not finished the report after 60 seconds. It is asked for again at the next sync.')
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00');
    Sleep::assertSleptTimes(MicrosoftAdsSpendSync::MaxPolls);
    Http::assertSentCount(2 + MicrosoftAdsSpendSync::MaxPolls);
});

it('stores nothing and keeps what was stored when the report holds no rows', function (?string $url) {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '412001', 'spend' => 500, 'source' => AdDataSource::MicrosoftApi]);
    answerMicrosoftAds(['poll' => Http::response(microsoftReportStatus('Success', $url))]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(0)
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00')
        ->and($this->account->fresh())->last_synced_at->toEqual(now())->last_sync_error->toBeNull();
    Http::assertSentCount(3);
})->with(['no download address' => [null], 'an empty download address' => ['']]);

it('says so when Microsoft Advertising could not prepare the report', function (array $status, string $error) {
    answerMicrosoftAds(['poll' => Http::response($status)]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe($error);
    Http::assertSentCount(3);
})->with([
    'an error' => [microsoftReportStatus('Error', null), 'Microsoft Advertising could not prepare the report (status Error). It is asked for again at the next sync.'],
    'no status' => [['ReportRequestStatus' => null], 'Microsoft Advertising could not prepare the report (status not given). It is asked for again at the next sync.'],
]);

it('says so when Microsoft Advertising does not say which report it is preparing', function (array $answer) {
    answerMicrosoftAds(['submit' => Http::response($answer)]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Microsoft Advertising did not say which report it is preparing. It is asked for again at the next sync.');
    Http::assertSentCount(2);
})->with([
    'no ID' => [[]],
    'an empty ID' => [['ReportRequestId' => '']],
    'an ID that is not text' => [['ReportRequestId' => ['30000001234567_0']]],
]);

it('asks for the report in the organization\'s time zone, or in Pacific time and never past its today', function (string $timeZone, string $since, string $until, string $reportTimeZone, array $start, array $end) {
    $this->organization->update(['timezone' => $timeZone]);
    answerMicrosoftAds(['poll' => Http::response(microsoftReportStatus('Success', null))]);

    $this->sync->sync($this->account, CarbonImmutable::parse($since), CarbonImmutable::parse($until));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/GenerateReport/Submit')
        && $request['ReportRequest']['Time'] === ['CustomDateRangeStart' => $start, 'CustomDateRangeEnd' => $end, 'ReportTimeZone' => $reportTimeZone]);
})->with([
    'India' => ['Asia/Kolkata', '2026-12-11', '2026-12-17', 'ChennaiKolkataMumbaiNewDelhi', ['Day' => 11, 'Month' => 12, 'Year' => 2026], ['Day' => 17, 'Month' => 12, 'Year' => 2026]],
    'UTC' => ['UTC', '2026-12-11', '2026-12-17', 'GreenwichMeanTimeDublinEdinburghLisbonLondon', ['Day' => 11, 'Month' => 12, 'Year' => 2026], ['Day' => 17, 'Month' => 12, 'Year' => 2026]],
    'New York' => ['America/New_York', '2026-12-11', '2026-12-17', 'EasternTimeUSCanada', ['Day' => 11, 'Month' => 12, 'Year' => 2026], ['Day' => 17, 'Month' => 12, 'Year' => 2026]],
    'a time zone Microsoft is asked in Pacific time for, up to Pacific today' => ['Africa/Nairobi', '2026-12-11', '2026-12-17', 'PacificTimeUSCanadaTijuana', ['Day' => 11, 'Month' => 12, 'Year' => 2026], ['Day' => 16, 'Month' => 12, 'Year' => 2026]],
    'only a day past Pacific today' => ['Africa/Nairobi', '2026-12-17', '2026-12-17', 'PacificTimeUSCanadaTijuana', ['Day' => 16, 'Month' => 12, 'Year' => 2026], ['Day' => 16, 'Month' => 12, 'Year' => 2026]],
]);

it('looks for the account through the pages of the user\'s accounts', function () {
    $others = array_map(fn (int $index): array => ['Id' => (string) (170000000 + $index), 'ParentCustomerId' => '251234567', 'CurrencyCode' => 'INR'], range(1, MicrosoftAdsSpendSync::AccountsPerPage));
    answerMicrosoftAds(['accounts' => fn (Request $request) => Http::response($request['PageInfo']['Index'] === 0 ? ['Accounts' => $others] : jsonFixture('microsoft/accounts'))]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(3);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/Accounts/Search') && $request['PageInfo'] === ['Index' => 1, 'Size' => 1000]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/GenerateReport/Submit') && $request->hasHeader('CustomerId', '259876543'));
});

it('says the user does not see the account, without requesting a report', function (Closure $accounts, int $searches) {
    answerMicrosoftAds(['accounts' => $accounts]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Microsoft Advertising does not show Priya (Microsoft) the account 180123456. Check the account ID (the number in the aid= part of the Microsoft Advertising address, not the account number), and that the user has access to the account.');
    Http::assertSentCount($searches);
})->with([
    'not among the accounts' => [fn () => Http::response(['Accounts' => [['Id' => '180654321', 'ParentCustomerId' => '251234567', 'CurrencyCode' => 'INR']]]), 1],
    'no accounts' => [fn () => Http::response(['Accounts' => []]), 1],
    'no account list' => [fn () => Http::response(['Accounts' => null]), 1],
    'without its customer' => [fn () => Http::response(['Accounts' => [['Id' => '180123456', 'ParentCustomerId' => null, 'CurrencyCode' => 'INR']]]), 1],
    'with a customer that is not a number' => [fn () => Http::response(['Accounts' => [['Id' => '180123456', 'ParentCustomerId' => '25/1', 'CurrencyCode' => 'INR']]]), 1],
    'not within ten pages' => [fn () => Http::response(['Accounts' => array_fill(0, MicrosoftAdsSpendSync::AccountsPerPage, ['Id' => '1', 'ParentCustomerId' => '2'])]), 10],
]);

it('accepts the account\'s currency however Microsoft writes it, and an account without one', function (?string $currency) {
    answerMicrosoftAds(['accounts' => Http::response(['Accounts' => [['Id' => 180123456, 'ParentCustomerId' => 259876543, 'CurrencyCode' => $currency]]])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(3);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/GenerateReport/Submit') && $request->hasHeader('CustomerId', '259876543'));
})->with(['inr', 'INR', null, '']);

it('refuses figures in another currency than the account\'s', function () {
    answerMicrosoftAds(['accounts' => Http::response(['Accounts' => [['Id' => '180123456', 'ParentCustomerId' => '259876543', 'CurrencyCode' => 'USD']]])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Microsoft Advertising reports this account in USD, but it is set up in INR.');
    Http::assertSentCount(1);
});

it('reads the report however its rows are written', function () {
    $csv = "\u{FEFF}".implode("\r\n", [
        'TimePeriod,CampaignId,CampaignName,AdGroupId,AdGroupName,AdId,AdTitle,Spend,Impressions,Clicks,ConversionsQualified',
        '12/1/2026,412001,"Home loan ""fast"" search",1230001,,8450001,"Rates from 8.4% \\","1,234,567.89",--,"1,200",--',
        '2026-12-02,412003,,,,,,0.5,1,1,0.4',
        '2/30/2026,412001,Home loan search,,,,,10,1,1,1',
        '2026-12-1,412001,Home loan search,,,,,10,1,1,1',
        '2026-12-02,,,,,,,10,1,1,1',
        '2026-12-02,412001,Too few columns',
        '',
    ]);
    answerMicrosoftAds(['download' => Http::response(microsoftAdsZip(['report.csv' => $csv]))]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(2);

    expect(AdSpendSnapshot::query()->orderBy('date')->get()->map(fn (AdSpendSnapshot $snapshot): array => [
        $snapshot->date->toDateString(), $snapshot->campaign_key, $snapshot->campaign_name, $snapshot->adset_key, $snapshot->adset_name, $snapshot->ad_key, $snapshot->ad_name,
        $snapshot->spend, $snapshot->impressions, $snapshot->clicks, $snapshot->reported_leads,
    ])->all())->toBe([
        ['2026-12-01', '412001', 'Home loan "fast" search', '1230001', null, '8450001', 'Rates from 8.4% \\', '1234567.89', 0, 1200, 0],
        ['2026-12-02', '412003', null, '', null, '', null, '0.50', 1, 1, 0],
    ]);
});

it('keeps names trimmed and at most 255 characters long', function () {
    $name = str_repeat('é', 300);
    answerMicrosoftAds(['download' => Http::response(microsoftAdsZip(['report.csv' => microsoftAdsReportCsv([
        '"2026-12-01","180123456","412001","  Home loan search  ","1230001","'.$name.'","8450001","'.$name.'","1","1","1","0"',
    ])]))]);

    $this->sync->sync($this->account, $this->since, $this->until);

    expect(AdSpendSnapshot::query()->sole())
        ->campaign_name->toBe('Home loan search')
        ->adset_name->toBe(str_repeat('é', 255))
        ->ad_name->toBe(str_repeat('é', 255));
});

it('says so when the report cannot be downloaded or opened, keeping what was stored', function (Closure $download, string $error) {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '412001', 'spend' => 500, 'source' => AdDataSource::MicrosoftApi]);
    answerMicrosoftAds(['download' => $download]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe($error)
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00');
})->with([
    'the address ran out' => [fn () => Http::response('<Error><Code>AuthenticationFailed</Code></Error>', 403), 'Microsoft Advertising\'s report could not be downloaded. It is asked for again at the next sync.'],
    'unreachable' => [fn () => throw new ConnectionException('timed out'), 'Microsoft Advertising\'s report could not be downloaded. It is asked for again at the next sync.'],
    'not a ZIP file' => [fn () => Http::response(microsoftAdsReportCsv()), 'Microsoft Advertising sent a report FLI could not open.'],
    'an empty ZIP file' => [fn () => Http::response(microsoftAdsZip([])), 'Microsoft Advertising sent a report FLI could not open.'],
    'two files' => [fn () => Http::response(microsoftAdsZip(['a.csv' => microsoftAdsReportCsv(), 'b.csv' => microsoftAdsReportCsv()])), 'Microsoft Advertising sent a report FLI could not open.'],
    'other columns' => [fn () => Http::response(microsoftAdsZip(['report.csv' => "Report Name: FLI spend\nGregorianDate,Spend\n2026-12-01,10\n"])), 'Microsoft Advertising sent a report without the columns FLI asked for.'],
    'without campaign IDs' => [fn () => Http::response(microsoftAdsZip(['report.csv' => "TimePeriod,CampaignName,Spend\n2026-12-01,Home loan search,10\n"])), 'Microsoft Advertising sent a report without the columns FLI asked for.'],
    'without days' => [fn () => Http::response(microsoftAdsZip(['report.csv' => "GregorianDate,CampaignId,Spend\n2026-12-01,412001,10\n"])), 'Microsoft Advertising sent a report without the columns FLI asked for.'],
    'without spend' => [fn () => Http::response(microsoftAdsZip(['report.csv' => "TimePeriod,CampaignId,Impressions\n2026-12-01,412001,10\n"])), 'Microsoft Advertising sent a report without the columns FLI asked for.'],
    'nothing in it' => [fn () => Http::response(microsoftAdsZip(['report.csv' => ''])), 'Microsoft Advertising sent a report without the columns FLI asked for.'],
]);

it('downloads no report from an address that is not https', function () {
    answerMicrosoftAds(['poll' => Http::response(microsoftReportStatus('Success', 'http://bingadsappsstorageprod.blob.core.windows.net/download/report.zip?sig=SIGNATURE'))]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Microsoft Advertising\'s report could not be downloaded. It is asked for again at the next sync.');
    Http::assertSentCount(3);
    expect(HttpCallLog::query()->where('operation', 'microsoft_report_download')->sole())
        ->url->toBe('not https')->successful->toBeFalse()->error->toBe('Not an https address');
});

it('logs a download Microsoft refused as failed, with its status', function () {
    answerMicrosoftAds(['download' => Http::response('<Error><Code>AuthenticationFailed</Code></Error>', 403)]);

    $this->sync->sync($this->account, $this->since, $this->until);

    expect(HttpCallLog::query()->where('operation', 'microsoft_report_download')->sole())
        ->status_code->toBe(403)->successful->toBeFalse()->error->toBe('Microsoft answered 403.');
});

it('refuses a report larger than FLI reads', function () {
    answerMicrosoftAds(['download' => Http::response(str_repeat('x', 20_000_001))]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Microsoft Advertising\'s report could not be downloaded. It is asked for again at the next sync.')
        ->and(HttpCallLog::query()->where('operation', 'microsoft_report_download')->sole()->error)->toBe('The report is larger than FLI reads.');
});

it('keeps what was stored, keeps the reason and raises an alert when Microsoft Advertising refuses, then resolves it', function (string $refused, int $status, ?array $body, string $error) {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '412001', 'spend' => 500, 'source' => AdDataSource::MicrosoftApi]);
    $failing = true;
    $answer = function (string $step, array $fixture) use (&$failing, $refused, $status, $body): Closure {
        return function () use (&$failing, $refused, $step, $fixture, $status, $body) {
            return $failing && $refused === $step ? Http::response($body, $status) : Http::response($fixture);
        };
    };
    answerMicrosoftAds([
        'accounts' => $answer('accounts', jsonFixture('microsoft/accounts')),
        'submit' => $answer('submit', jsonFixture('microsoft/report_submitted')),
        'poll' => $answer('poll', microsoftReportStatus('Success', null)),
    ]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00')
        ->and($this->account->fresh())->last_sync_error->toBe($error)->last_synced_at->toBeNull()
        ->and(Alert::query()->sole())
        ->key->toBe('ad_account.sync.'.$this->account->id)
        ->severity->toBe(AlertSeverity::Warning)
        ->title->toBe('Spend of "Acme Microsoft" could not be read from Microsoft Advertising')
        ->message->toBe($error)
        ->context->toBe(['ad_account_id' => $this->account->id]);
    Http::assertSentCount(['accounts' => 1, 'submit' => 2, 'poll' => 3][$refused]);

    $failing = false;

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(0)
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved)
        ->and($this->account->fresh()->last_sync_error)->toBeNull();
})->with([
    'no access to the account' => ['submit', 400, microsoftAdsFault(106, 'UserIsNotAuthorized', 'The user is not authorized to perform this action.'), 'Microsoft Advertising refused Priya (Microsoft) access to account 180123456 (106 UserIsNotAuthorized: The user is not authorized to perform this action.). The user needs access to the account in Microsoft Advertising.'],
    'no access to the account\'s reports' => ['poll', 400, microsoftAdsFault(2003, 'ReportingServiceAccountNotAuthorized', 'The specified report request contains at least one account that you do not have privileges to access.'), 'Microsoft Advertising refused Priya (Microsoft) access to account 180123456 (2003 ReportingServiceAccountNotAuthorized: The specified report request contains at least one account that you do not have privileges to access.). The user needs access to the account in Microsoft Advertising.'],
    'forbidden' => ['accounts', 403, null, 'Microsoft Advertising refused Priya (Microsoft) access to account 180123456 (Microsoft Advertising answered 403.). The user needs access to the account in Microsoft Advertising.'],
    'too many calls' => ['submit', 400, microsoftAdsFault(117, 'CallRateExceeded', 'You have exceeded the number of calls that you are allowed to make in a minute.'), 'Microsoft Advertising could not answer now (117 CallRateExceeded: You have exceeded the number of calls that you are allowed to make in a minute.). It is read again at the next sync.'],
    'too many reports at once' => ['submit', 400, microsoftAdsFault(207, 'ConcurrentRequestOverLimit', 'You have already reached the maximum number of concurrent report requests.'), 'Microsoft Advertising could not answer now (207 ConcurrentRequestOverLimit: You have already reached the maximum number of concurrent report requests.). It is read again at the next sync.'],
    'an internal error' => ['poll', 400, microsoftAdsFault(0, 'InternalError', 'An unidentified error has occurred.'), 'Microsoft Advertising could not answer now (0 InternalError: An unidentified error has occurred.). It is read again at the next sync.'],
    'throttled' => ['accounts', 429, null, 'Microsoft Advertising could not answer now (Microsoft Advertising answered 429.). It is read again at the next sync.'],
    'Microsoft down' => ['accounts', 503, null, 'Microsoft Advertising could not answer now (Microsoft Advertising answered 503.). It is read again at the next sync.'],
    'another refusal' => ['submit', 400, microsoftAdsFault(2010, 'ReportingServiceInvalidCustomDateRangeEnd', 'The report time contains a custom date range end value that is not valid.'), 'Microsoft Advertising answered 400: 2010 ReportingServiceInvalidCustomDateRangeEnd: The report time contains a custom date range end value that is not valid.'],
    'errors at the top level' => ['submit', 400, ['Errors' => [['Code' => 2010, 'ErrorCode' => 'ReportingServiceInvalidCustomDateRangeEnd', 'Message' => 'Not valid.']]], 'Microsoft Advertising answered 400: 2010 ReportingServiceInvalidCustomDateRangeEnd: Not valid.'],
    'a code without a message' => ['submit', 400, ['ApplicationFault' => ['OperationErrors' => [['Code' => '2010', 'ErrorCode' => '', 'Message' => '']]]], 'Microsoft Advertising answered 400: 2010'],
    'a message without a code' => ['submit', 400, ['ApplicationFault' => ['BatchErrors' => [['Message' => 'Not valid.']]]], 'Microsoft Advertising answered 400: Not valid.'],
    'a long message' => ['submit', 400, microsoftAdsFault(2010, 'X', str_repeat('x', 400)), 'Microsoft Advertising answered 400: 2010 X: '.str_repeat('x', 292).'...'],
    'no reason' => ['submit', 404, null, 'Microsoft Advertising answered 404.'],
]);

it('reports a refused sign-in or developer token, and the next sync renews the access first', function (int $status, ?array $body, string $described) {
    $refused = true;
    answerMicrosoftAds(['accounts' => function () use (&$refused, $status, $body) {
        return $refused ? Http::response($body, $status) : Http::response(jsonFixture('microsoft/accounts'));
    }]);
    Http::fake(['login.microsoftonline.com/*' => Http::response([...jsonFixture('microsoft/token'), 'access_token' => 'EwB-renewed', 'refresh_token' => 'M.C5-rotated'])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe("Microsoft Advertising refused the sign-in of Priya (Microsoft) or FLI's developer token ({$described}). The next sync renews the sign-in; if this stays, connect the user again under Integrations → Ad platform accounts and check FLI's developer token.")
        ->and($this->connection->fresh())->access_token_expires_at->toBeNull()->is_active->toBeTrue();

    $refused = false;

    expect($this->sync->sync($this->account->fresh(), $this->since, $this->until))->toBe(3)
        ->and($this->connection->fresh())->access_token->toBe('EwB-renewed')->refresh_token->toBe('M.C5-rotated');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/Accounts/Search') && $request->hasHeader('Authorization', 'Bearer EwB-renewed'));
})->with([
    'invalid credentials' => [400, microsoftAdsFault(105, 'InvalidCredentials', 'Authentication failed. Either supplied credentials are invalid or the account is inactive'), '105 InvalidCredentials: Authentication failed. Either supplied credentials are invalid or the account is inactive'],
    'an access token that ran out' => [400, microsoftAdsFault(109, 'AuthenticationTokenExpired', 'Authentication token expired. Please renew it or obtain a new token.'), '109 AuthenticationTokenExpired: Authentication token expired. Please renew it or obtain a new token.'],
    'unauthorised' => [401, null, 'Microsoft Advertising answered 401.'],
]);

it('keeps the reason when Microsoft Advertising cannot be reached', function () {
    answerMicrosoftAds(['accounts' => fn () => throw new ConnectionException('Connection timed out')]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Microsoft Advertising could not answer now (Could not reach Microsoft Advertising: Connection timed out). It is read again at the next sync.');
});

it('does not call Microsoft Advertising for an account it cannot read', function (Closure $breakIt, string $error) {
    Http::fake();
    $breakIt($this->account, $this->connection);

    expect($this->sync->sync($this->account->fresh(), $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe($error);
    Http::assertNothingSent();
})->with([
    'no Microsoft Advertising user' => [fn (AdAccount $account) => $account->update(['ad_platform_connection_id' => null]), 'Choose a connected Microsoft Advertising user and enter the account ID.'],
    'the account number instead of its ID' => [fn (AdAccount $account) => $account->update(['external_id' => 'F123ABCD']), 'Choose a connected Microsoft Advertising user and enter the account ID.'],
    'no account ID' => [fn (AdAccount $account) => $account->update(['external_id' => null]), 'Choose a connected Microsoft Advertising user and enter the account ID.'],
    'an account ID too long' => [fn (AdAccount $account) => $account->update(['external_id' => str_repeat('1', 20)]), 'Choose a connected Microsoft Advertising user and enter the account ID.'],
    'a member of another platform' => [fn (AdAccount $account, AdPlatformConnection $connection) => $connection->update(['platform' => AdPlatform::LinkedIn]), 'Choose a connected Microsoft Advertising user and enter the account ID.'],
    'read from imports' => [fn (AdAccount $account) => $account->update(['source' => AdDataSource::Import]), 'Choose a connected Microsoft Advertising user and enter the account ID.'],
    'a disconnected user' => [fn (AdAccount $account, AdPlatformConnection $connection) => $connection->update(['is_active' => false]), 'The Microsoft Advertising user Priya (Microsoft) is disconnected. Connect them again under Integrations → Ad platform accounts.'],
]);

it('takes an account ID only as the number Microsoft Advertising uses', function (?string $value, string $accountId) {
    expect(MicrosoftAdsSpendSync::accountId($value))->toBe($accountId);
})->with([
    'a number' => ['180123456', '180123456'],
    'with spaces' => [' 180123456 ', '180123456'],
    'the account number' => ['F123ABCD', ''],
    'an address' => ['https://ui.ads.microsoft.com/campaign/vnext/overview?aid=180123456', ''],
    'nothing' => [null, ''],
    'too long' => [str_repeat('1', 20), ''],
]);

it('reads Microsoft Advertising accounts from the command, for organizations whose plan includes ad spend', function () {
    answerMicrosoftAds();
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn () => AdAccount::factory()->create(['platform' => AdPlatform::Microsoft, 'name' => 'Trial', 'external_id' => '999', 'source' => AdDataSource::MicrosoftApi, 'ad_platform_connection_id' => AdPlatformConnection::factory()->microsoft()->create()->id]));

    $this->artisan('fynnhub:ads-sync', ['--days' => 2])
        ->expectsOutputToContain('Acme Microsoft: 3 campaign days.')
        ->doesntExpectOutputToContain('Trial')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/GenerateReport/Submit')
        && $request['ReportRequest']['Time']['CustomDateRangeStart'] === ['Day' => 16, 'Month' => 12, 'Year' => 2026]
        && $request['ReportRequest']['Time']['CustomDateRangeEnd'] === ['Day' => 17, 'Month' => 12, 'Year' => 2026]);
    Http::assertSentCount(4);
});
