<?php

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Plan;
use App\Models\AdAccount;
use App\Models\AdSpendSnapshot;
use App\Models\Alert;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\MetaConnection;
use App\Models\Organization;
use App\Services\Ads\AdSpendSyncs;
use App\Services\Ads\GoogleAdsSpendSync;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.google.client_id' => '1234567890-fli.apps.googleusercontent.com',
        'fynnhub.google.client_secret' => 'GOCSPX-test-client-secret',
    ]);
    $this->connection = GoogleConnection::factory()->create([
        'google_email' => 'ads@agency.example',
        'scopes' => ['openid', 'https://www.googleapis.com/auth/adwords'],
        'access_token' => 'ya29.current',
        'access_token_expires_at' => now()->addDays(3),
    ]);
    $this->account = AdAccount::factory()->create([
        'platform' => AdPlatform::Google,
        'name' => 'Acme Google Ads',
        'external_id' => '123-456-7890',
        'source' => AdDataSource::GoogleAdsApi,
        'google_connection_id' => $this->connection->id,
        'login_customer_id' => '987-654-3210',
    ]);
    $this->sync = app(GoogleAdsSpendSync::class);
    $this->since = CarbonImmutable::parse('2026-12-01');
    $this->until = CarbonImmutable::parse('2026-12-02');
});

/**
 * A Google Ads API refusal in the shape of Google's REST errors.
 *
 * @return array<string, mixed>
 */
function googleAdsError(int $status, string $statusName, string $category, string $code, string $message): array
{
    return jsonFixture('google/ads_error', ['STATUS_CODE' => (string) $status, 'STATUS_MESSAGE' => 'Request failed.', 'STATUS' => $statusName, 'CATEGORY' => $category, 'ERROR_CODE' => $code, 'ERROR_MESSAGE' => $message]);
}

/**
 * Google Ads answers the account's currency, then the report's pages from
 * the fixtures.
 */
function answerGoogleAds(): void
{
    Http::fake(['googleads.googleapis.com/*' => fn (Request $request) => Http::response(match (true) {
        str_contains((string) $request['query'], 'FROM customer') => jsonFixture('google/ads_customer'),
        ($request['pageToken'] ?? null) === 'CJ3RzNOCMhIUCgdiYXRjaGVz' => jsonFixture('google/ads_ad_group_ads_page_2'),
        default => jsonFixture('google/ads_ad_group_ads_page_1'),
    })]);
}

it('reads every page of daily figures per ad through the manager account and stores them', function () {
    answerGoogleAds();

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(2);

    expect(AdSpendSnapshot::query()->orderBy('date')->orderBy('ad_key')->get()->map(fn (AdSpendSnapshot $snapshot): array => [
        $snapshot->date->toDateString(), $snapshot->campaign_key, $snapshot->campaign_name, $snapshot->adset_key, $snapshot->adset_name, $snapshot->ad_key, $snapshot->ad_name,
        $snapshot->spend, $snapshot->impressions, $snapshot->clicks, $snapshot->reported_leads, $snapshot->currency, $snapshot->source,
    ])->all())->toBe([
        ['2026-12-01', '20001', 'Home loan search', '30001', 'Home loan rates', '40001', null, '1250.50', 4200, 120, 3, 'INR', AdDataSource::GoogleAdsApi],
        ['2026-12-01', '20001', 'Home loan search', '30001', 'Home loan rates', '40002', 'Rates from 8.4%', '300.00', 900, 15, 0, 'INR', AdDataSource::GoogleAdsApi],
        ['2026-12-02', '20001', 'Home loan search', '30001', 'Home loan rates', '40001', null, '800.00', 3100, 90, 3, 'INR', AdDataSource::GoogleAdsApi],
    ]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://googleads.googleapis.com/v26/customers/1234567890/googleAds:search'
        && $request->hasHeader('Authorization', 'Bearer ya29.current')
        && $request->hasHeader('login-customer-id', '9876543210')
        && $request->data() === ['query' => 'SELECT customer.currency_code FROM customer']);
    Http::assertSent(fn (Request $request): bool => $request->data() === ['query' => "SELECT segments.date, campaign.id, campaign.name, ad_group.id, ad_group.name, ad_group_ad.ad.id, ad_group_ad.ad.name, metrics.cost_micros, metrics.impressions, metrics.clicks, metrics.conversions FROM ad_group_ad WHERE segments.date BETWEEN '2026-12-01' AND '2026-12-02'"]);
    Http::assertSent(fn (Request $request): bool => ($request['pageToken'] ?? null) === 'CJ3RzNOCMhIUCgdiYXRjaGVz');
    Http::assertSentCount(3);
    expect($this->account->fresh())->last_synced_at->toEqual(now())->last_sync_error->toBeNull()
        ->and(HttpCallLog::query()->pluck('operation')->unique()->all())->toBe(['google_ads_search']);
});

it('reads an account the Google account reaches directly without naming a manager', function () {
    answerGoogleAds();
    config(['fynnhub.google.ads_url' => 'https://googleads.googleapis.com/v26/']);
    $this->account->update(['login_customer_id' => null]);

    expect($this->sync->sync($this->account->fresh(), $this->since, $this->until))->toBe(2);

    Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('login-customer-id'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://googleads.googleapis.com/v26/customers/1234567890/googleAds:search');
});

it('leaves out rows without a campaign or a day, and names ads, ad groups and campaigns that have no ID by their name', function () {
    Http::fake(['googleads.googleapis.com/*' => fn (Request $request) => Http::response(str_contains((string) $request['query'], 'FROM customer') ? jsonFixture('google/ads_customer') : ['results' => [
        ['segments' => ['date' => '2026-12-01'], 'metrics' => ['costMicros' => '5000000']],
        ['campaign' => ['id' => '20001'], 'metrics' => ['costMicros' => '5000000']],
        ['campaign' => ['id' => '20001'], 'segments' => ['date' => 'yesterday']],
        'not a row',
        ['campaign' => ['id' => '  ', 'name' => ' Brand '], 'adGroup' => ['name' => 'Brand terms'], 'adGroupAd' => ['ad' => ['name' => str_repeat('Acme Lending ', 25)]], 'segments' => ['date' => '2026-12-02']],
    ], 'nextPageToken' => ''])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(1)
        ->and(AdSpendSnapshot::query()->sole())
        ->campaign_key->toBe('name:brand')->campaign_id->toBeNull()->campaign_name->toBe('Brand')
        ->adset_key->toBe('name:brand terms')->ad_key->toStartWith('name:acme lending acme lending')
        ->ad_name->toStartWith('Acme Lending')->ad_name->toHaveLength(255)
        ->spend->toBe('0.00')->impressions->toBe(0)->clicks->toBe(0)->reported_leads->toBe(0);
    Http::assertSentCount(2);
});

it('keeps what was stored, keeps the reason and raises an alert when Google Ads refuses, then resolves it', function (int $status, ?array $body, string $error) {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '20001', 'spend' => 500, 'source' => AdDataSource::GoogleAdsApi]);
    $failing = true;
    Http::fake([
        'googleads.googleapis.com/*' => function (Request $request) use (&$failing, $status, $body) {
            return match (true) {
                $failing => Http::response($body, $status),
                str_contains((string) $request['query'], 'FROM customer') => Http::response(jsonFixture('google/ads_customer')),
                default => Http::response(['results' => []]),
            };
        },
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.renewed', 'expires_in' => 3599, 'token_type' => 'Bearer']),
    ]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00')
        ->and($this->account->fresh())->last_sync_error->toBe($error)->last_synced_at->toBeNull()
        ->and(Alert::query()->sole())
        ->key->toBe('ad_account.sync.'.$this->account->id)
        ->severity->toBe(AlertSeverity::Warning)
        ->title->toBe('Spend of "Acme Google Ads" could not be read from Google Ads')
        ->message->toBe($error)
        ->context->toBe(['ad_account_id' => $this->account->id]);
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'googleads.googleapis.com')))->toHaveCount(1);

    $failing = false;

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(0)
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved)
        ->and($this->account->fresh()->last_sync_error)->toBeNull();
})->with([
    'no access to the customer' => [403, googleAdsError(403, 'PERMISSION_DENIED', 'authorizationError', 'USER_PERMISSION_DENIED', "User doesn't have permission to access customer."), "Google Ads refused ads@agency.example access to customer 123-456-7890 (USER_PERMISSION_DENIED: User doesn't have permission to access customer.). The Google account needs access to it, directly or through the manager account entered."],
    'not an Ads user' => [401, googleAdsError(401, 'UNAUTHENTICATED', 'authenticationError', 'NOT_ADS_USER', 'The login used to generate the access token is not associated with any Google Ads account.'), 'Google Ads refused ads@agency.example access to customer 123-456-7890 (NOT_ADS_USER: The login used to generate the access token is not associated with any Google Ads account.). The Google account needs access to it, directly or through the manager account entered.'],
    'project not approved' => [403, googleAdsError(403, 'PERMISSION_DENIED', 'authorizationError', 'CLOUD_PROJECT_NOT_APPROVED_FOR_PRODUCTION', 'The Google Cloud project is not approved for production.'), "Google has not approved FLI's Google Cloud project for the Google Ads API on live accounts yet (CLOUD_PROJECT_NOT_APPROVED_FOR_PRODUCTION: The Google Cloud project is not approved for production.). The owner applies for it in the Google Cloud console (O-07)."],
    'too many calls' => [429, googleAdsError(429, 'RESOURCE_EXHAUSTED', 'quotaError', 'RESOURCE_EXHAUSTED', 'Too many requests.'), 'Google Ads could not answer now (RESOURCE_EXHAUSTED: Too many requests.). It is read again at the next sync.'],
    'quota for the moment' => [400, googleAdsError(400, 'INVALID_ARGUMENT', 'quotaError', 'RESOURCE_TEMPORARILY_EXHAUSTED', 'Too many requests for now.'), 'Google Ads could not answer now (RESOURCE_TEMPORARILY_EXHAUSTED: Too many requests for now.). It is read again at the next sync.'],
    'Google down' => [500, null, 'Google Ads could not answer now (Google answered 500.). It is read again at the next sync.'],
    'a developer token code' => [403, googleAdsError(403, 'PERMISSION_DENIED', 'authorizationError', 'DEVELOPER_TOKEN_NOT_APPROVED', 'The developer token is only approved for use with test accounts.'), "Google has not approved FLI's Google Cloud project for the Google Ads API on live accounts yet (DEVELOPER_TOKEN_NOT_APPROVED: The developer token is only approved for use with test accounts.). The owner applies for it in the Google Cloud console (O-07)."],
    'a long message' => [400, googleAdsError(400, 'INVALID_ARGUMENT', 'queryError', 'BAD_FIELD_NAME', str_repeat('x', 400)), 'Google Ads answered 400: BAD_FIELD_NAME: '.str_repeat('x', 300).'...'],
    'something else' => [400, googleAdsError(400, 'INVALID_ARGUMENT', 'queryError', 'BAD_FIELD_NAME', 'Unrecognized field in the query.'), 'Google Ads answered 400: BAD_FIELD_NAME: Unrecognized field in the query.'],
    'Google\'s documented shape' => [400, ['code' => 3, 'message' => 'Request contains an invalid argument.', 'details' => [['@type' => 'type.googleapis.com/google.ads.googleads.v26.errors.GoogleAdsFailure', 'errors' => [['errorCode' => ['requestError' => 'REQUIRED_FIELD_MISSING'], 'message' => 'Required field was not specified.']]]]], 'Google Ads answered 400: REQUIRED_FIELD_MISSING: Required field was not specified.'],
    'a plain Google refusal' => [403, googleApiError(403, 'PERMISSION_DENIED', 'Request had insufficient authentication scopes.'), 'Google Ads refused ads@agency.example access to customer 123-456-7890 (Request had insufficient authentication scopes.). The Google account needs access to it, directly or through the manager account entered.'],
]);

it('keeps the reason when Google Ads cannot be reached', function () {
    Http::fake(['googleads.googleapis.com/*' => fn () => throw new ConnectionException('Connection timed out')]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Google Ads could not answer now (Could not reach Google: Connection timed out). It is read again at the next sync.');
});

it('keeps what was stored when a later page of figures is refused', function () {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '20001', 'spend' => 500, 'source' => AdDataSource::GoogleAdsApi]);
    Http::fake(['googleads.googleapis.com/*' => fn (Request $request) => match (true) {
        str_contains((string) $request['query'], 'FROM customer') => Http::response(jsonFixture('google/ads_customer')),
        ($request['pageToken'] ?? null) === null => Http::response(jsonFixture('google/ads_ad_group_ads_page_1')),
        default => Http::response(null, 500),
    }]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Google Ads could not answer now (Google answered 500.). It is read again at the next sync.')
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00');
    Http::assertSentCount(3);
});

it('keeps what was stored when Google Ads has more pages than one sync reads', function () {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '20001', 'spend' => 500, 'source' => AdDataSource::GoogleAdsApi]);
    Http::fake(['googleads.googleapis.com/*' => fn (Request $request) => Http::response(str_contains((string) $request['query'], 'FROM customer')
        ? jsonFixture('google/ads_customer')
        : [...jsonFixture('google/ads_ad_group_ads_page_2'), 'nextPageToken' => 'MORE'])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Google Ads has more figures for these days than one sync reads. Read fewer days at a time.')
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00');
    Http::assertSentCount(1 + GoogleAdsSpendSync::MaxPages);
});

it('refuses figures in another currency than the account\'s', function () {
    Http::fake(['googleads.googleapis.com/*' => Http::response(['results' => [['customer' => ['currencyCode' => 'USD']]]])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('Google Ads reports this account in USD, but it is set up in INR.')
        ->and(AdSpendSnapshot::query()->count())->toBe(0);
    Http::assertSentCount(1);
});

it('does not call Google Ads for an account it cannot read', function (Closure $breakIt, string $error) {
    $breakIt($this->account, $this->connection);

    expect($this->sync->sync($this->account->fresh(), $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe($error);
    Http::assertNothingSent();
})->with([
    'no Google account' => [fn (AdAccount $account) => $account->update(['google_connection_id' => null]), 'Choose a Google account connected with Google Ads access and enter the 10-digit customer ID.'],
    'a customer ID too short' => [fn (AdAccount $account) => $account->update(['external_id' => '123-456-789']), 'Choose a Google account connected with Google Ads access and enter the 10-digit customer ID.'],
    'read from imports' => [fn (AdAccount $account) => $account->update(['source' => AdDataSource::Import]), 'Choose a Google account connected with Google Ads access and enter the 10-digit customer ID.'],
    'no Google Ads access given' => [fn (AdAccount $account, GoogleConnection $connection) => $connection->update(['scopes' => ['openid', GoogleConnection::AnalyticsScope]]), 'The Google account ads@agency.example has not given FLI access to Google Ads spend. Connect it again under Integrations → Google accounts and leave that box ticked.'],
]);

it('reads nothing through an API for an account fed by imports', function () {
    $this->account->update(['source' => AdDataSource::Import, 'google_connection_id' => null]);

    expect(app(AdSpendSyncs::class)->sync($this->account->fresh(), $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBeNull()
        ->and(Alert::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('reads Meta and Google Ads accounts from the command, for organizations whose plan includes ad spend', function () {
    Http::fake([
        'googleads.googleapis.com/*' => fn (Request $request) => Http::response(str_contains((string) $request['query'], 'FROM customer') ? jsonFixture('google/ads_customer') : jsonFixture('google/ads_ad_group_ads_page_2')),
        'graph.facebook.com/*' => Http::response(['data' => []]),
    ]);
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret']);
    AdAccount::factory()->create(['name' => 'Acme Meta', 'external_id' => '555', 'source' => AdDataSource::MetaApi, 'meta_connection_id' => MetaConnection::factory()->create()->id]);
    AdAccount::factory()->create(['platform' => AdPlatform::Google, 'name' => 'Imported', 'external_id' => '111-222-3333']);
    AdAccount::factory()->create(['platform' => AdPlatform::Google, 'name' => 'Paused', 'external_id' => '111-222-4444', 'source' => AdDataSource::GoogleAdsApi, 'google_connection_id' => $this->connection->id, 'is_active' => false]);
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn () => AdAccount::factory()->create(['platform' => AdPlatform::Google, 'name' => 'Trial', 'external_id' => '111-222-5555', 'source' => AdDataSource::GoogleAdsApi, 'google_connection_id' => GoogleConnection::factory()->create()->id]));

    $this->artisan('fynnhub:ads-sync', ['--days' => 2])
        ->expectsOutputToContain('Acme Google Ads: 1 campaign days.')
        ->expectsOutputToContain('Acme Meta: 0 campaign days.')
        ->doesntExpectOutputToContain('Imported')
        ->doesntExpectOutputToContain('Paused')
        ->doesntExpectOutputToContain('Trial')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_contains((string) ($request['query'] ?? ''), "BETWEEN '2026-12-16' AND '2026-12-17'"));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '1112225555') || str_contains($request->url(), '1112224444'));
});
