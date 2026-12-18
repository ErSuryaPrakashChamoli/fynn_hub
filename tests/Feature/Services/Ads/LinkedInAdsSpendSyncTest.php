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
use App\Services\Ads\LinkedInAdsSpendSync;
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
    $this->connection = AdPlatformConnection::factory()->create(['name' => 'Priya (LinkedIn)', 'access_token' => 'AQV-current', 'access_token_expires_at' => now()->addDays(40)]);
    $this->account = AdAccount::factory()->create([
        'platform' => AdPlatform::LinkedIn,
        'name' => 'Acme LinkedIn',
        'external_id' => '508123456',
        'source' => AdDataSource::LinkedInApi,
        'ad_platform_connection_id' => $this->connection->id,
    ]);
    $this->sync = app(LinkedInAdsSpendSync::class);
    $this->since = CarbonImmutable::parse('2026-12-01');
    $this->until = CarbonImmutable::parse('2026-12-02');
});

/**
 * A LinkedIn API refusal in the shape of LinkedIn's errors.
 *
 * @return array<string, mixed>
 */
function linkedInError(int $status, string $code, string $message): array
{
    return jsonFixture('linkedin/error', ['STATUS' => (string) $status, 'SERVICE_ERROR_CODE' => (string) $status, 'CODE' => $code, 'MESSAGE' => $message]);
}

/**
 * LinkedIn answers the ad account, its daily figures per campaign and the
 * campaigns' names from the fixtures.
 */
function answerLinkedIn(): void
{
    Http::fake(['api.linkedin.com/*' => fn (Request $request) => Http::response(match (true) {
        str_contains($request->url(), '/adAnalytics') => jsonFixture('linkedin/ad_analytics'),
        str_contains($request->url(), '/adCampaigns') => jsonFixture('linkedin/ad_campaigns'),
        default => jsonFixture('linkedin/ad_account'),
    })]);
}

it('reads the daily figures per campaign with their names and stores them', function () {
    config(['fynnhub.linkedin_ads.api_url' => 'https://api.linkedin.com/rest/']);
    answerLinkedIn();

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(3);

    expect(AdSpendSnapshot::query()->orderBy('date')->orderBy('campaign_key')->get()->map(fn (AdSpendSnapshot $snapshot): array => [
        $snapshot->date->toDateString(), $snapshot->campaign_key, $snapshot->campaign_id, $snapshot->campaign_name, $snapshot->adset_key, $snapshot->ad_key,
        $snapshot->spend, $snapshot->impressions, $snapshot->clicks, $snapshot->reported_leads, $snapshot->currency, $snapshot->source,
    ])->all())->toBe([
        ['2026-12-01', '301001', '301001', 'Home loan lead forms', '', '', '1520.75', 4100, 62, 4, 'INR', AdDataSource::LinkedInApi],
        ['2026-12-01', '301002', '301002', 'Business loan awareness', '', '', '300.50', 900, 11, 0, 'INR', AdDataSource::LinkedInApi],
        ['2026-12-02', '301001', '301001', 'Home loan lead forms', '', '', '980.00', 2500, 40, 2, 'INR', AdDataSource::LinkedInApi],
    ]);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.linkedin.com/rest/adAccounts/508123456'
        && $request->hasHeader('Authorization', 'Bearer AQV-current')
        && $request->hasHeader('Linkedin-Version', '202611')
        && $request->hasHeader('X-Restli-Protocol-Version', '2.0.0'));
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.linkedin.com/rest/adAnalytics?q=analytics&pivot=CAMPAIGN&timeGranularity=DAILY'
        .'&dateRange=(start:(year:2026,month:12,day:1),end:(year:2026,month:12,day:2))&accounts=List(urn%3Ali%3AsponsoredAccount%3A508123456)'
        .'&fields=dateRange,pivotValues,costInLocalCurrency,impressions,clicks,oneClickLeads');
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.linkedin.com/rest/adAccounts/508123456/adCampaigns?ids=List(301001,301002)');
    Http::assertSentCount(3);
    expect($this->account->fresh())->last_synced_at->toEqual(now())->last_sync_error->toBeNull()
        ->and(HttpCallLog::query()->orderBy('id')->pluck('operation')->all())->toBe(['linkedin_ad_account', 'linkedin_ad_analytics', 'linkedin_ad_campaigns']);
});

it('keeps the figures under the campaign IDs when LinkedIn does not give the names', function () {
    Http::fake(['api.linkedin.com/*' => fn (Request $request) => match (true) {
        str_contains($request->url(), '/adAnalytics') => Http::response(jsonFixture('linkedin/ad_analytics')),
        str_contains($request->url(), '/adCampaigns') => Http::response(['results' => ['301001' => ['id' => 301001, 'name' => '  '], '301002' => 'not a campaign']]),
        default => Http::response(jsonFixture('linkedin/ad_account')),
    }]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(3)
        ->and(AdSpendSnapshot::query()->whereNotNull('campaign_name')->count())->toBe(0);
});

it('keeps campaign names trimmed and at most 255 characters long', function () {
    Http::fake(['api.linkedin.com/*' => fn (Request $request) => Http::response(match (true) {
        str_contains($request->url(), '/adAnalytics') => jsonFixture('linkedin/ad_analytics'),
        str_contains($request->url(), '/adCampaigns') => ['results' => ['301001' => ['id' => 301001, 'name' => ' Home loan lead forms '], '301002' => ['id' => 301002, 'name' => str_repeat('é', 300)]]],
        default => jsonFixture('linkedin/ad_account'),
    })]);

    $this->sync->sync($this->account, $this->since, $this->until);

    expect(AdSpendSnapshot::query()->where('campaign_key', '301001')->pluck('campaign_name')->unique()->all())->toBe(['Home loan lead forms'])
        ->and(AdSpendSnapshot::query()->where('campaign_key', '301002')->sole()->campaign_name)->toBe(str_repeat('é', 255));
});

it('asks for the names of at most 100 campaigns at a time', function () {
    $elements = array_map(fn (int $campaign): array => ['pivotValues' => ['urn:li:sponsoredCampaign:'.$campaign], 'dateRange' => ['start' => ['year' => 2026, 'month' => 12, 'day' => 1]], 'costInLocalCurrency' => '1'], range(1, 101));
    Http::fake(['api.linkedin.com/*' => fn (Request $request) => Http::response(match (true) {
        str_contains($request->url(), '/adAnalytics') => ['elements' => $elements],
        str_contains($request->url(), '/adCampaigns') => ['results' => []],
        default => jsonFixture('linkedin/ad_account'),
    })]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(101);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'adCampaigns?ids=List('.implode(',', range(1, 100)).')'));
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'adCampaigns?ids=List(101)'));
});

it('leaves out rows without a campaign or a real day', function () {
    Http::fake(['api.linkedin.com/*' => fn (Request $request) => Http::response(match (true) {
        str_contains($request->url(), '/adAnalytics') => ['elements' => [
            ['pivotValues' => ['urn:li:sponsoredCreative:301001'], 'dateRange' => ['start' => ['year' => 2026, 'month' => 12, 'day' => 1]], 'costInLocalCurrency' => '10'],
            ['pivotValues' => [], 'dateRange' => ['start' => ['year' => 2026, 'month' => 12, 'day' => 1]], 'costInLocalCurrency' => '10'],
            ['pivotValues' => ['urn:li:sponsoredCampaign:301001'], 'dateRange' => ['start' => ['year' => 2026, 'month' => 2, 'day' => 30]], 'costInLocalCurrency' => '10'],
            ['pivotValues' => ['urn:li:sponsoredCampaign:301001'], 'dateRange' => ['start' => ['year' => '2026', 'month' => 12, 'day' => 1]], 'costInLocalCurrency' => '10'],
            ['pivotValues' => ['urn:li:sponsoredCampaign:301001']],
            'not a row',
            ['pivotValues' => ['urn:li:sponsoredCampaign:301002'], 'dateRange' => ['start' => ['year' => 2026, 'month' => 12, 'day' => 2]]],
        ]],
        str_contains($request->url(), '/adCampaigns') => ['results' => []],
        default => jsonFixture('linkedin/ad_account'),
    })]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(1)
        ->and(AdSpendSnapshot::query()->sole())
        ->campaign_key->toBe('301002')->date->toDateString()->toBe('2026-12-02')
        ->spend->toBe('0.00')->impressions->toBe(0)->clicks->toBe(0)->reported_leads->toBe(0);
});

it('keeps what was stored, keeps the reason and raises an alert when LinkedIn refuses, then resolves it', function (string $refused, int $status, ?array $body, string $error) {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '301001', 'spend' => 500, 'source' => AdDataSource::LinkedInApi]);
    $failing = true;
    Http::fake(['api.linkedin.com/*' => function (Request $request) use (&$failing, $refused, $status, $body) {
        return match (true) {
            $failing && str_contains($request->url(), $refused) => Http::response($body, $status),
            str_contains($request->url(), '/adAnalytics') => Http::response(['elements' => []]),
            default => Http::response(jsonFixture('linkedin/ad_account')),
        };
    }]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00')
        ->and($this->account->fresh())->last_sync_error->toBe($error)->last_synced_at->toBeNull()
        ->and(Alert::query()->sole())
        ->key->toBe('ad_account.sync.'.$this->account->id)
        ->severity->toBe(AlertSeverity::Warning)
        ->title->toBe('Spend of "Acme LinkedIn" could not be read from LinkedIn')
        ->message->toBe($error)
        ->context->toBe(['ad_account_id' => $this->account->id]);
    Http::assertSentCount($refused === '/adAnalytics' ? 2 : 1);

    $failing = false;

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(0)
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved)
        ->and($this->account->fresh()->last_sync_error)->toBeNull();
})->with([
    'no role on the account' => ['/adAccounts/', 403, linkedInError(403, 'NO_PERMISSION_ON_ENTITY', 'Not enough permissions to access: adAccounts.GET.20261101'), "LinkedIn refused Priya (LinkedIn) access to ad account 508123456 (NO_PERMISSION_ON_ENTITY: Not enough permissions to access: adAccounts.GET.20261101). The member needs a role on the ad account (Viewer is enough), and while FLI's LinkedIn app is in LinkedIn's development tier the ad account must also be added to the app."],
    'no reporting access' => ['/adAnalytics', 403, linkedInError(403, 'USER_NOT_AUTHORIZED', 'Ensure the r_ads_reporting permission is granted.'), "LinkedIn refused Priya (LinkedIn) access to ad account 508123456 (USER_NOT_AUTHORIZED: Ensure the r_ads_reporting permission is granted.). The member needs a role on the ad account (Viewer is enough), and while FLI's LinkedIn app is in LinkedIn's development tier the ad account must also be added to the app."],
    'throttled' => ['/adAnalytics', 429, linkedInError(429, 'TOO_MANY_REQUESTS', 'Resource level throttle limit for calls to this resource is reached.'), 'LinkedIn could not answer now (TOO_MANY_REQUESTS: Resource level throttle limit for calls to this resource is reached.). It is read again at the next sync.'],
    'LinkedIn down' => ['/adAccounts/', 503, null, 'LinkedIn could not answer now (LinkedIn answered 503.). It is read again at the next sync.'],
    'a version LinkedIn no longer serves' => ['/adAccounts/', 426, ['message' => 'Requested version 20251101 is not active', 'status' => 426, 'code' => 'NONEXISTENT_VERSION'], 'LinkedIn answered 426: NONEXISTENT_VERSION: Requested version 20251101 is not active'],
    'a message without a code' => ['/adAnalytics', 400, ['message' => 'Invalid param. Please see errorDetails for more information.', 'status' => 400], 'LinkedIn answered 400: Invalid param. Please see errorDetails for more information.'],
    'a long message' => ['/adAnalytics', 400, ['message' => str_repeat('x', 400), 'status' => 400], 'LinkedIn answered 400: '.str_repeat('x', 300).'...'],
    'an empty message' => ['/adAnalytics', 400, ['message' => '', 'status' => 400], 'LinkedIn answered 400.'],
    'no reason' => ['/adAccounts/', 404, null, 'LinkedIn answered 404.'],
]);

it('reports a refused sign-in, and the next sync switches the member off with an alert', function () {
    Http::fake(['api.linkedin.com/*' => Http::response(linkedInError(401, 'REVOKED_ACCESS_TOKEN', 'The token used in the request has been revoked by the user'), 401)]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('LinkedIn refused the sign-in of Priya (LinkedIn) (REVOKED_ACCESS_TOKEN: The token used in the request has been revoked by the user). Connect them again under Integrations → Ad platform accounts.')
        ->and($this->connection->fresh()->access_token_expires_at)->toBeNull();

    expect($this->sync->sync($this->account->fresh(), $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('LinkedIn no longer accepts the sign-in of Priya (LinkedIn). Connect them again under Integrations → Ad platform accounts.')
        ->and($this->connection->fresh())->is_active->toBeFalse()->access_token->toBeNull()
        ->and(Alert::query()->where('key', 'ad_platform.token_invalid.'.$this->connection->id)->sole()->severity)->toBe(AlertSeverity::Critical);
    Http::assertSentCount(1);
});

it('keeps the reason when LinkedIn cannot be reached', function () {
    Http::fake(['api.linkedin.com/*' => fn () => throw new ConnectionException('Connection timed out')]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('LinkedIn could not answer now (Could not reach LinkedIn: Connection timed out). It is read again at the next sync.');
});

it('refuses more rows than LinkedIn returns in one answer, keeping what was stored', function () {
    AdSpendSnapshot::factory()->create(['ad_account_id' => $this->account->id, 'date' => '2026-12-01', 'campaign_id' => '301001', 'spend' => 500, 'source' => AdDataSource::LinkedInApi]);
    $row = ['pivotValues' => ['urn:li:sponsoredCampaign:301001'], 'dateRange' => ['start' => ['year' => 2026, 'month' => 12, 'day' => 1]], 'costInLocalCurrency' => '1'];
    Http::fake(['api.linkedin.com/*' => fn (Request $request) => Http::response(str_contains($request->url(), '/adAnalytics')
        ? ['elements' => array_fill(0, LinkedInAdsSpendSync::MaxRows, $row)]
        : jsonFixture('linkedin/ad_account'))]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('LinkedIn has more figures for these days than one request returns. Read fewer days at a time.')
        ->and(AdSpendSnapshot::query()->sole()->spend)->toBe('500.00');
});

it('accepts the account\'s currency however LinkedIn writes it', function () {
    Http::fake(['api.linkedin.com/*' => fn (Request $request) => Http::response(match (true) {
        str_contains($request->url(), '/adAnalytics') => jsonFixture('linkedin/ad_analytics'),
        str_contains($request->url(), '/adCampaigns') => ['results' => []],
        default => ['id' => 508123456, 'currency' => 'inr'],
    })]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBe(3)
        ->and($this->account->fresh()->last_sync_error)->toBeNull();
});

it('refuses figures in another currency than the account\'s', function () {
    Http::fake(['api.linkedin.com/*' => Http::response(['id' => 508123456, 'currency' => 'usd'])]);

    expect($this->sync->sync($this->account, $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe('LinkedIn reports this account in usd, but it is set up in INR.');
    Http::assertSentCount(1);
});

it('does not call LinkedIn for an account it cannot read', function (Closure $breakIt, string $error) {
    $breakIt($this->account, $this->connection);

    expect($this->sync->sync($this->account->fresh(), $this->since, $this->until))->toBeNull()
        ->and($this->account->fresh()->last_sync_error)->toBe($error);
    Http::assertNothingSent();
})->with([
    'no LinkedIn member' => [fn (AdAccount $account) => $account->update(['ad_platform_connection_id' => null]), 'Choose a connected LinkedIn member and enter the ad account ID.'],
    'an account ID that is not a number' => [fn (AdAccount $account) => $account->update(['external_id' => 'act_508123456']), 'Choose a connected LinkedIn member and enter the ad account ID.'],
    'no account ID' => [fn (AdAccount $account) => $account->update(['external_id' => null]), 'Choose a connected LinkedIn member and enter the ad account ID.'],
    'an account ID too long' => [fn (AdAccount $account) => $account->update(['external_id' => str_repeat('1', 20)]), 'Choose a connected LinkedIn member and enter the ad account ID.'],
    'a user of another platform' => [fn (AdAccount $account, AdPlatformConnection $connection) => $connection->update(['platform' => AdPlatform::Microsoft]), 'Choose a connected LinkedIn member and enter the ad account ID.'],
    'read from imports' => [fn (AdAccount $account) => $account->update(['source' => AdDataSource::Import]), 'Choose a connected LinkedIn member and enter the ad account ID.'],
    'a disconnected member' => [fn (AdAccount $account, AdPlatformConnection $connection) => $connection->update(['is_active' => false]), 'The LinkedIn member Priya (LinkedIn) is disconnected. Connect them again under Integrations → Ad platform accounts.'],
    'access that ran out' => [fn (AdAccount $account, AdPlatformConnection $connection) => $connection->update(['access_token_expires_at' => now()->subMinute()]), 'LinkedIn no longer accepts the sign-in of Priya (LinkedIn). Connect them again under Integrations → Ad platform accounts.'],
]);

it('takes an ad account ID as a number or as LinkedIn\'s URN', function (?string $value, string $accountId) {
    expect(LinkedInAdsSpendSync::accountId($value))->toBe($accountId);
})->with([
    'a number' => ['508123456', '508123456'],
    'with spaces' => [' 508123456 ', '508123456'],
    'a URN' => ['urn:li:sponsoredAccount:508123456', '508123456'],
    'another URN' => ['urn:li:sponsoredCampaign:508123456', ''],
    'letters' => ['act_508123456', ''],
    'nothing' => [null, ''],
    'too long' => [str_repeat('1', 20), ''],
]);

it('reads LinkedIn accounts from the command, for organizations whose plan includes ad spend', function () {
    answerLinkedIn();
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn () => AdAccount::factory()->create(['platform' => AdPlatform::LinkedIn, 'name' => 'Trial', 'external_id' => '999', 'source' => AdDataSource::LinkedInApi, 'ad_platform_connection_id' => AdPlatformConnection::factory()->create()->id]));

    $this->artisan('fynnhub:ads-sync', ['--days' => 2])
        ->expectsOutputToContain('Acme LinkedIn: 3 campaign days.')
        ->doesntExpectOutputToContain('Trial')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'dateRange=(start:(year:2026,month:12,day:16),end:(year:2026,month:12,day:17))'));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'adAccounts/999'));
});
