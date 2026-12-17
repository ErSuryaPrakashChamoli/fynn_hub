<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Enums\Plan;
use App\Jobs\ImportGoogleFigures;
use App\Models\Alert;
use App\Models\GoogleAnalyticsDay;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Models\Website;
use App\Services\Google\GoogleAnalyticsImport;
use App\Services\Google\SearchConsoleImport;
use App\Services\Website\GoogleAnalyticsFigures;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.google.client_id' => '1234567890-fli.apps.googleusercontent.com',
        'fynnhub.google.client_secret' => 'GOCSPX-test-client-secret',
    ]);
    $this->connection = GoogleConnection::factory()->create(['google_email' => 'reports@agency.example', 'access_token' => 'ya29.current']);
    $this->website = Website::factory()->googleAnalytics($this->connection)->create(['name' => 'Acme Lending']);
});

/**
 * A GA4 report row in the order FLI asks for its dimensions and metrics.
 *
 * @param  list<string>  $dimensions  date, channel group, source, medium
 * @param  list<int|float|string>  $metrics  sessions, new users, page views, engaged sessions, key events
 * @return array<string, mixed>
 */
function ga4Row(array $dimensions, array $metrics): array
{
    return [
        'dimensionValues' => array_map(fn (string $value): array => ['value' => $value], $dimensions),
        'metricValues' => array_map(fn (int|float|string $value): array => ['value' => (string) $value], $metrics),
    ];
}

/**
 * The fixture report with other rows and row count.
 *
 * @param  list<array<string, mixed>>|null  $rows
 * @return array<string, mixed>
 */
function ga4Report(?array $rows = null, ?int $rowCount = null): array
{
    $report = jsonFixture('google/ga4_run_report');

    if ($rows !== null) {
        $report['rows'] = $rows;
        $report['rowCount'] = $rowCount ?? count($rows);
    } elseif ($rowCount !== null) {
        $report['rowCount'] = $rowCount;
    }

    return $report;
}

function importGa4(Website $website, string $from = '2026-12-15', string $until = '2026-12-16'): ?int
{
    return app(GoogleAnalyticsImport::class)->import($website->fresh(), CarbonImmutable::parse($from), CarbonImmutable::parse($until));
}

it('reads the website\'s days from its GA4 property as the connected account and keeps them per channel, source and medium', function () {
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(ga4Report())]);

    expect(importGa4($this->website))->toBe(4);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://analyticsdata.googleapis.com/v1beta/properties/345678901:runReport'
        && $request->hasHeader('Authorization', 'Bearer ya29.current')
        && $request->data() === [
            'dateRanges' => [['startDate' => '2026-12-15', 'endDate' => '2026-12-16']],
            'dimensions' => [['name' => 'date'], ['name' => 'sessionDefaultChannelGroup'], ['name' => 'sessionSource'], ['name' => 'sessionMedium']],
            'metrics' => [['name' => 'sessions'], ['name' => 'newUsers'], ['name' => 'screenPageViews'], ['name' => 'engagedSessions'], ['name' => 'keyEvents']],
            'limit' => '10000',
            'offset' => '0',
        ]);
    expect(GoogleAnalyticsDay::query()->orderBy('date')->orderBy('channel_group')->get()->map(fn (GoogleAnalyticsDay $day): array => [
        $day->date->toDateString(), $day->channel_group, $day->source, $day->medium, $day->sessions, $day->new_users, $day->page_views, $day->engaged_sessions, $day->key_events,
    ])->all())->toBe([
        ['2026-12-15', 'Organic Search', 'google', 'organic', 120, 80, 310, 75, 6.0],
        ['2026-12-15', 'Paid Social', 'facebook', 'paid', 40, 35, 52, 12, 2.5],
        ['2026-12-16', 'Direct', '(direct)', '(none)', 30, 20, 45, 18, 0.0],
        ['2026-12-16', 'Organic Search', 'google', 'organic', 100, 60, 250, 65, 4.0],
    ])
        ->and(GoogleAnalyticsDay::query()->pluck('organization_id')->unique()->all())->toBe([$this->organization->id])
        ->and($this->website->fresh())->ga4_imported_at->toEqual(now())->ga4_last_error->toBeNull()
        ->and(HttpCallLog::query()->sole())->integration->toBe(Integration::Google)->operation->toBe('ga4_report')->status_code->toBe(200);
});

it('replaces the days it read and keeps the others', function () {
    $kept = GoogleAnalyticsDay::factory()->for($this->website)->create(['date' => '2026-12-14', 'sessions' => 9]);
    GoogleAnalyticsDay::factory()->for($this->website)->create(['date' => '2026-12-15', 'sessions' => 999]);
    GoogleAnalyticsDay::factory()->for($this->website)->create(['date' => '2026-12-16', 'channel_group' => 'Referral', 'source' => 'old.example', 'medium' => 'referral']);
    $later = GoogleAnalyticsDay::factory()->for($this->website)->create(['date' => '2026-12-17', 'sessions' => 7]);
    $otherWebsite = GoogleAnalyticsDay::factory()->create(['date' => '2026-12-15']);
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(ga4Report())]);

    importGa4($this->website);

    expect($this->website->googleAnalyticsDays()->count())->toBe(6)
        ->and($this->website->googleAnalyticsDays()->whereDate('date', '2026-12-15')->sum('sessions'))->toBe(160)
        ->and($this->website->googleAnalyticsDays()->where('channel_group', 'Referral')->exists())->toBeFalse()
        ->and($kept->fresh()->sessions)->toBe(9)
        ->and($later->fresh()->sessions)->toBe(7)
        ->and($otherWebsite->fresh())->not->toBeNull();
});

it('leaves out days outside those asked for and adds up rows that become the same', function () {
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(ga4Report([
        ga4Row(['20261214', 'Direct', '(direct)', '(none)'], [5, 5, 5, 5, 0]),
        ga4Row(['20261215', 'Referral', '', 'referral'], [3, 2, 4, 1, 1]),
        ga4Row(['20261215', 'Referral', '  ', 'referral'], [2, 1, 2, 2, 0.5]),
        ga4Row(['(other)', 'Direct', '(direct)', '(none)'], [7, 7, 7, 7, 7]),
        ga4Row(['20261216', 'Organic Search', 'google', 'organic'], ['not a number', 4, 6, 3, 1]),
        ga4Row(['20261217', 'Direct', '(direct)', '(none)'], [5, 5, 5, 5, 0]),
    ]))]);

    expect(importGa4($this->website))->toBe(2)
        ->and(GoogleAnalyticsDay::query()->orderBy('date')->get()->map(fn (GoogleAnalyticsDay $day): array => [$day->date->toDateString(), $day->source, $day->sessions, $day->new_users, $day->page_views, $day->engaged_sessions, $day->key_events])->all())
        ->toBe([
            ['2026-12-15', '(not set)', 5, 3, 6, 3, 1.5],
            ['2026-12-16', 'google', 0, 4, 6, 3, 1.0],
        ]);
});

it('shortens values longer than FLI keeps, adding up rows that then match', function () {
    $source = str_repeat('s', 191);
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(ga4Report([
        ga4Row(['20261215', str_repeat('c', 70), $source.'-one', str_repeat('m', 120)], [1, 1, 1, 1, 0]),
        ga4Row(['20261215', str_repeat('c', 70), $source.'-two', str_repeat('m', 120)], [2, 2, 2, 2, 0]),
    ]))]);

    importGa4($this->website);

    expect(GoogleAnalyticsDay::query()->sole())
        ->channel_group->toBe(str_repeat('c', 60))
        ->source->toBe($source)
        ->medium->toBe(str_repeat('m', 100))
        ->sessions->toBe(3);
});

it('keeps sources that differ only in case apart, as GA4 does', function () {
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(ga4Report([
        ga4Row(['20261215', 'Referral', 'google', 'referral'], [1, 1, 1, 1, 0]),
        ga4Row(['20261215', 'Referral', 'Google', 'referral'], [2, 2, 2, 2, 0]),
    ]))]);

    expect(importGa4($this->website))->toBe(2)
        ->and(GoogleAnalyticsDay::query()->orderBy('sessions')->get()->map(fn (GoogleAnalyticsDay $day): array => [$day->source, $day->sessions, $day->dimensions_hash])->all())->toBe([
            ['google', 1, GoogleAnalyticsDay::hashOf('Referral', 'google', 'referral')],
            ['Google', 2, GoogleAnalyticsDay::hashOf('Referral', 'Google', 'referral')],
        ]);
});

it('asks for the next rows while GA4 has more', function () {
    Http::fake(['analyticsdata.googleapis.com/*' => Http::sequence()
        ->push(ga4Report([ga4Row(['20261215', 'Direct', '(direct)', '(none)'], [1, 1, 1, 1, 0])], 15_000))
        ->push(ga4Report([ga4Row(['20261216', 'Direct', '(direct)', '(none)'], [2, 2, 2, 2, 0])], 15_000)),
    ]);

    expect(importGa4($this->website))->toBe(2);

    $offsets = collect(Http::recorded())->map(fn (array $pair): string => $pair[0]['offset'])->all();
    expect($offsets)->toBe(['0', '10000']);
});

it('stops after 20 requests, however many rows GA4 says it has', function () {
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(ga4Report(rowCount: 5_000_000))]);

    importGa4($this->website);

    Http::assertSentCount(20);
    expect(collect(Http::recorded())->last()[0]['offset'])->toBe('190000');
});

it('keeps why GA4 refused, raises an alert, and keeps the figures it had', function (Closure $answer, string $reason) {
    $kept = GoogleAnalyticsDay::factory()->for($this->website)->create(['date' => '2026-12-15']);
    Http::fake(['analyticsdata.googleapis.com/*' => $answer]);

    expect(importGa4($this->website))->toBeNull()
        ->and($this->website->fresh())->ga4_last_error->toBe($reason)->ga4_imported_at->toBeNull()
        ->and($kept->fresh())->not->toBeNull()
        ->and(Alert::query()->sole())
        ->key->toBe('google.analytics.'.$this->website->id)
        ->severity->toBe(AlertSeverity::Warning)
        ->integration->toBe(Integration::Google)
        ->title->toBe('Google Analytics figures were not imported')
        ->message->toBe('Acme Lending: '.$reason);
})->with([
    'no access to the property' => [fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'User does not have sufficient permissions for this property.'), 403), 'The Google account reports@agency.example cannot read GA4 property 345678901 (User does not have sufficient permissions for this property.). Give it at least Viewer access in Google Analytics → Admin → Property access management.'],
    'no such property' => [fn () => Http::response(googleApiError(404, 'NOT_FOUND', 'Requested entity was not found.'), 404), 'Google Analytics has no property 345678901 (Requested entity was not found.).'],
    'quota used up' => [fn () => Http::response(googleApiError(429, 'RESOURCE_EXHAUSTED', 'Exhausted property tokens per day.'), 429), 'Google Analytics could not answer now (429: Exhausted property tokens per day.). It is tried again on the next import.'],
    'a server error' => [fn () => Http::response(googleApiError(503, 'UNAVAILABLE', 'The service is currently unavailable.'), 503), 'Google Analytics could not answer now (503: The service is currently unavailable.). It is tried again on the next import.'],
    'no answer' => [fn () => throw new ConnectionException('cURL error 28: timed out'), 'Google Analytics could not answer now (no answer: Could not reach Google: cURL error 28: timed out). It is tried again on the next import.'],
    'a request it refused' => [fn () => Http::response(googleApiError(400, 'INVALID_ARGUMENT', 'Field keyEvents is not a valid metric.'), 400), 'Google Analytics refused the report (400: Field keyEvents is not a valid metric.).'],
]);

it('resolves the alert and clears the reason once an import works again', function () {
    Http::fake(['analyticsdata.googleapis.com/*' => Http::sequence()
        ->push(googleApiError(429, 'RESOURCE_EXHAUSTED', 'Exhausted property tokens per day.'), 429)
        ->push(ga4Report()),
    ]);

    importGa4($this->website);
    importGa4($this->website);

    expect($this->website->fresh()->ga4_last_error)->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('renews the access token on the next import after GA4 refuses it', function () {
    Http::fake([
        'analyticsdata.googleapis.com/*' => Http::sequence()
            ->push(googleApiError(401, 'UNAUTHENTICATED', 'Request had invalid authentication credentials.'), 401)
            ->push(ga4Report()),
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.renewed', 'expires_in' => 3599, 'token_type' => 'Bearer']),
    ]);

    importGa4($this->website);
    expect($this->connection->fresh()->access_token_expires_at)->toBeNull();

    importGa4($this->website);

    expect(collect(Http::recorded())->last()[0]->header('Authorization'))->toBe(['Bearer ya29.renewed'])
        ->and(GoogleAnalyticsDay::query()->count())->toBe(4);
});

it('does not ask GA4 through an account that has not given FLI Google Analytics access', function () {
    $this->connection->update(['scopes' => ['openid', GoogleConnection::DataManagerScope]]);
    Http::fake();

    expect(importGa4($this->website))->toBeNull()
        ->and($this->website->fresh()->ga4_last_error)->toBe('The Google account reports@agency.example has not given FLI access to Google Analytics. Connect it again under Integrations → Google accounts and leave that box ticked.');
    Http::assertNothingSent();
});

it('does nothing for a website without a GA4 property', function (Closure $website) {
    Http::fake();

    expect(importGa4($website()))->toBeNull();

    Http::assertNothingSent();
    expect(Alert::query()->count())->toBe(0);
})->with([
    'no Google account' => fn () => Website::factory()->create(),
    'a Google account but no property' => fn () => Website::factory()->create(['google_connection_id' => test()->connection->id]),
]);

it('connects a website to a GA4 property the account can read, and imports its last 30 days', function (string $entered) {
    Bus::fake([ImportGoogleFigures::class]);
    $website = Website::factory()->create(['ga4_last_error' => 'Google Analytics refused the report (400: Bad request.).']);
    Http::fake([
        'analyticsdata.googleapis.com/*' => Http::response(ga4Report([])),
        'analyticsadmin.googleapis.com/*' => Http::response(jsonFixture('google/ga4_account_summaries')),
    ]);

    app(GoogleAnalyticsImport::class)->connect($website, $this->connection->id, $entered);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://analyticsdata.googleapis.com/v1beta/properties/345678901:runReport'
        && $request['dateRanges'] === [['startDate' => '2026-12-16', 'endDate' => '2026-12-16']]
        && $request['limit'] === '1');
    expect($website->fresh())
        ->google_connection_id->toBe($this->connection->id)
        ->ga4_property_id->toBe('345678901')
        ->ga4_property_name->toBe('Acme – GA4')
        ->ga4_last_error->toBeNull()
        ->importsGoogleAnalytics()->toBeTrue();
    Bus::assertDispatched(ImportGoogleFigures::class, fn (ImportGoogleFigures $job): bool => $job->kind === ImportGoogleFigures::Analytics && $job->id === $website->id && $job->days === 30);
})->with([
    'its ID' => ' 345678901 ',
    'its resource name' => 'properties/345678901',
]);

it('connects a property the account cannot list by name, without a name', function () {
    Bus::fake([ImportGoogleFigures::class]);
    Http::fake([
        'analyticsdata.googleapis.com/*' => Http::response(ga4Report([])),
        'analyticsadmin.googleapis.com/*' => Http::response(jsonFixture('google/ga4_account_summaries')),
    ]);

    app(GoogleAnalyticsImport::class)->connect($website = Website::factory()->create(), $this->connection->id, '999999999');

    expect($website->fresh())->ga4_property_id->toBe('999999999')->ga4_property_name->toBeNull();
});

it('refuses a Google account or property FLI cannot import from, and saves nothing', function (Closure $connection, string $property, Closure $answer, string $field, string $message) {
    Bus::fake([ImportGoogleFigures::class]);
    $website = Website::factory()->create();
    Http::fake(['analyticsdata.googleapis.com/*' => $answer]);

    expect(fn () => app(GoogleAnalyticsImport::class)->connect($website, $connection(), $property))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()[$field] ?? null)->toBe([$message]));

    expect($website->fresh())->google_connection_id->toBeNull()->ga4_property_id->toBeNull();
    Bus::assertNotDispatched(ImportGoogleFigures::class);
})->with([
    'no Google account' => [fn () => null, '345678901', fn () => Http::response(ga4Report([])), 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
    'another organization\'s account' => [fn () => TenantContext::run(Organization::factory()->create(), fn (): int => GoogleConnection::factory()->create()->id), '345678901', fn () => Http::response(ga4Report([])), 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
    'an account without Google Analytics access' => [fn () => GoogleConnection::factory()->onlyFor(GoogleConnection::DataManagerScope)->create(['google_email' => 'ads@agency.example'])->id, '345678901', fn () => Http::response(ga4Report([])), 'google_connection_id', 'ads@agency.example cannot be used for Google Analytics: connect it again under Integrations → Google accounts with that box ticked, or choose another.'],
    'a disconnected account' => [fn () => GoogleConnection::factory()->inactive()->create(['google_email' => 'old@agency.example'])->id, '345678901', fn () => Http::response(ga4Report([])), 'google_connection_id', 'old@agency.example cannot be used for Google Analytics: connect it again under Integrations → Google accounts with that box ticked, or choose another.'],
    'a name instead of the property ID' => [fn () => GoogleConnection::factory()->create()->id, 'AcmeGA4', fn () => Http::response(ga4Report([])), 'ga4_property_id', 'The property ID is a number: in Google Analytics, Admin → Property settings.'],
    'a measurement ID instead of the property ID' => [fn () => GoogleConnection::factory()->create()->id, 'G-ABC123DEF4', fn () => Http::response(ga4Report([])), 'ga4_property_id', 'The property ID is a number: in Google Analytics, Admin → Property settings.'],
    'a property the account cannot read' => [fn () => GoogleConnection::factory()->create(['google_email' => 'ga@agency.example'])->id, '345678901', fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'User does not have sufficient permissions for this property.'), 403), 'ga4_property_id', 'The Google account ga@agency.example cannot read GA4 property 345678901 (User does not have sufficient permissions for this property.). Give it at least Viewer access in Google Analytics → Admin → Property access management.'],
    'Google Analytics not answering' => [fn () => GoogleConnection::factory()->create()->id, '345678901', fn () => Http::response(googleApiError(503, 'UNAVAILABLE', 'The service is currently unavailable.'), 503), 'ga4_property_id', 'Google Analytics could not answer now (503: The service is currently unavailable.). Try again in a few minutes.'],
]);

it('refuses to connect through a Google sign-in that Google no longer accepts', function () {
    Bus::fake([ImportGoogleFigures::class]);
    $this->connection->forceFill(['access_token_expires_at' => now()->subMinute()])->save();
    $website = Website::factory()->create();
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

    expect(fn () => app(GoogleAnalyticsImport::class)->connect($website, $this->connection->id, '345678901'))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()['ga4_property_id'] ?? null)->toBe(['Google no longer accepts the sign-in of reports@agency.example. Connect it again under Integrations → Google accounts.']));
    expect($website->fresh()->ga4_property_id)->toBeNull();
    Bus::assertNothingDispatched();
});

it('stops importing a website but keeps its figures, and resolves its alert', function () {
    $day = GoogleAnalyticsDay::factory()->for($this->website)->create();
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'No access.'), 403)]);
    importGa4($this->website);

    app(GoogleAnalyticsImport::class)->disconnect($this->website->fresh());

    expect($this->website->fresh())
        ->google_connection_id->toBeNull()
        ->ga4_property_id->toBeNull()
        ->ga4_property_name->toBeNull()
        ->ga4_last_error->toBeNull()
        ->importsGoogleAnalytics()->toBeFalse()
        ->and($day->fresh())->not->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('lists the GA4 properties the account can see, page by page', function () {
    $second = ['accountSummaries' => [['displayName' => 'Cityside', 'propertySummaries' => [['property' => 'properties/567890123', 'displayName' => 'Cityside']]]]];
    Http::fake(['analyticsadmin.googleapis.com/*' => Http::sequence()
        ->push([...jsonFixture('google/ga4_account_summaries'), 'nextPageToken' => 'page-2'])
        ->push($second),
    ]);

    expect(app(GoogleAnalyticsImport::class)->properties($this->connection))->toBe([
        'properties' => [
            '345678901' => 'Acme – GA4 (345678901) · Acme Lending',
            '345678902' => 'Acme blog (345678902) · Acme Lending',
            '456789012' => 'Bright Homes site (456789012) · Bright Homes',
            '567890123' => 'Cityside (567890123) · Cityside',
        ],
        'error' => null,
    ]);

    $requests = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0]);
    expect($requests->map(fn (Request $request): string => $request->method().' '.$request->url())->all())->toBe([
        'GET https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200',
        'GET https://analyticsadmin.googleapis.com/v1beta/accountSummaries?pageSize=200&pageToken=page-2',
    ])
        ->and($requests->first()->header('Authorization'))->toBe(['Bearer ya29.current']);
});

it('says why the properties could not be listed', function (Closure $connection, Closure $answer, string $error) {
    Http::fake(['analyticsadmin.googleapis.com/*' => $answer]);

    expect(app(GoogleAnalyticsImport::class)->properties($connection()))->toBe(['properties' => [], 'error' => $error]);
})->with([
    'refused' => [fn () => GoogleConnection::factory()->create(), fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'Google Analytics Admin API has not been used in project 1234567890 before or it is disabled.'), 403), 'Google Analytics did not list the properties: Google Analytics Admin API has not been used in project 1234567890 before or it is disabled.'],
    'no Google Analytics access' => [fn () => GoogleConnection::factory()->onlyFor()->create(['google_email' => 'none@agency.example']), fn () => Http::response([]), 'The Google account none@agency.example has not given FLI access to Google Analytics. Connect it again under Integrations → Google accounts and leave that box ticked.'],
]);

it('remembers the properties for five minutes, but not a failure to list them', function () {
    Http::fake(['analyticsadmin.googleapis.com/*' => Http::sequence()
        ->push(googleApiError(503, 'UNAVAILABLE', 'Try again.'), 503)
        ->push(jsonFixture('google/ga4_account_summaries'))
        ->push(['accountSummaries' => []]),
    ]);
    $import = app(GoogleAnalyticsImport::class);

    expect($import->cachedProperties($this->connection)['error'])->toBe('Google Analytics did not list the properties: Try again.')
        ->and($import->cachedProperties($this->connection)['properties'])->toHaveCount(3)
        ->and($import->cachedProperties($this->connection)['properties'])->toHaveCount(3);

    $this->travel(301)->seconds();

    expect($import->cachedProperties($this->connection)['properties'])->toBe([]);
    Http::assertSentCount(3);
});

it('imports the asked days up to yesterday in the organization\'s time zone, in that organization', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 01:00', 'Asia/Kolkata'));
    $other = Organization::factory()->create(['timezone' => 'America/New_York']);
    $theirs = TenantContext::run($other, fn (): Website => Website::factory()->googleAnalytics()->create());
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(ga4Report([]))]);

    (new ImportGoogleFigures(ImportGoogleFigures::Analytics, $this->website->id, 30))->handle(app(GoogleAnalyticsImport::class), app(SearchConsoleImport::class));
    (new ImportGoogleFigures(ImportGoogleFigures::Analytics, $theirs->id, 500))->handle(app(GoogleAnalyticsImport::class), app(SearchConsoleImport::class));

    $ranges = collect(Http::recorded())->map(fn (array $pair): array => $pair[0]['dateRanges'][0])->all();
    expect($ranges)->toBe([
        ['startDate' => '2026-11-17', 'endDate' => '2026-12-16'],
        ['startDate' => '2026-09-17', 'endDate' => '2026-12-15'],
    ])
        ->and(TenantContext::id())->toBe($this->organization->id)
        ->and($theirs->fresh()->ga4_imported_at)->not->toBeNull();
});

it('reads one website at a time', function () {
    $job = new ImportGoogleFigures(ImportGoogleFigures::Analytics, $this->website->id, 30);

    expect($job->uniqueId())->toBe('google-import:analytics:'.$this->website->id)
        ->and((new ImportGoogleFigures(ImportGoogleFigures::SearchConsole, $this->website->id, 30))->uniqueId())->not->toBe($job->uniqueId());
});

it('imports nightly the organization\'s last days for every website connected to a GA4 property whose plan includes website analytics', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 02:00', 'Asia/Kolkata'));
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn (): Website => Website::factory()->googleAnalytics(propertyId: '111111111')->create());
    Website::factory()->googleAnalytics(propertyId: '222222222')->create(['is_active' => false]);
    Website::factory()->create();
    Website::factory()->create(['name' => 'Bright Homes', 'google_connection_id' => $this->connection->id]);
    Http::fake(['analyticsdata.googleapis.com/*' => Http::response(ga4Report())]);

    $this->artisan('fynnhub:google-imports')
        ->expectsOutputToContain('Acme Lending: 4 Google Analytics rows.')
        ->doesntExpectOutputToContain('Bright Homes')
        ->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/properties/345678901:runReport')
        && $request['dateRanges'] === [['startDate' => '2026-12-12', 'endDate' => '2026-12-16']]);
});

it('says which websites could not be imported, and goes on with the others', function () {
    Website::factory()->googleAnalytics(propertyId: '222222222')->create(['name' => 'Bright Homes']);
    Http::fake([
        'analyticsdata.googleapis.com/v1beta/properties/345678901:runReport' => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'No access.'), 403),
        'analyticsdata.googleapis.com/v1beta/properties/222222222:runReport' => Http::response(ga4Report()),
    ]);

    $this->artisan('fynnhub:google-imports', ['--days' => 2])
        ->expectsOutputToContain('Acme Lending: The Google account reports@agency.example cannot read GA4 property 345678901')
        ->expectsOutputToContain('Bright Homes: 4 Google Analytics rows.')
        ->assertSuccessful();

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/properties/222222222:runReport')
        && $request['dateRanges'] === [['startDate' => '2026-12-15', 'endDate' => '2026-12-16']]);
});

it('imports nothing while Google sign-in is not configured', function () {
    config(['fynnhub.google.client_id' => null]);
    Http::fake();

    $this->artisan('fynnhub:google-imports')->expectsOutputToContain('Google sign-in is not configured')->assertSuccessful();

    Http::assertNothingSent();
});

it('adds up a website\'s figures over a period, by channel and by source', function () {
    $website = Website::factory()->create();
    $day = fn (string $date, string $channel, string $source, string $medium, int $sessions, int $engaged, float $keyEvents) => GoogleAnalyticsDay::factory()->for($website)->create([
        'date' => $date, 'channel_group' => $channel, 'source' => $source, 'medium' => $medium,
        'sessions' => $sessions, 'new_users' => intdiv($sessions, 2), 'page_views' => $sessions * 2, 'engaged_sessions' => $engaged, 'key_events' => $keyEvents,
    ]);
    $day('2026-12-01', 'Organic Search', 'google', 'organic', 100, 60, 4);
    $day('2026-12-02', 'Organic Search', 'google', 'organic', 50, 30, 1.5);
    $day('2026-12-02', 'Organic Search', 'bing', 'organic', 10, 5, 0);
    $day('2026-12-02', 'Paid Social', 'facebook', 'paid', 40, 5, 2);
    $day('2026-11-30', 'Direct', '(direct)', '(none)', 1000, 1000, 100);
    GoogleAnalyticsDay::factory()->create(['date' => '2026-12-01', 'sessions' => 500]);
    $figures = app(GoogleAnalyticsFigures::class);
    [$from, $until] = [CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-02')];

    expect($figures->totals($website, $from, $until))->toBe([
        'sessions' => 200,
        'new_users' => 100,
        'page_views' => 400,
        'engaged_sessions' => 100,
        'engagement_rate' => 50.0,
        'key_events' => 7.5,
        'days' => 2,
    ])
        ->and($figures->channels($website, $from, $until)->all())->toBe([
            ['channel_group' => 'Organic Search', 'sessions' => 160, 'share' => 80.0, 'engaged_sessions' => 95, 'key_events' => 5.5],
            ['channel_group' => 'Paid Social', 'sessions' => 40, 'share' => 20.0, 'engaged_sessions' => 5, 'key_events' => 2.0],
        ])
        ->and($figures->sources($website, $from, $until, 2)->all())->toBe([
            ['source' => 'google', 'medium' => 'organic', 'sessions' => 150, 'engaged_sessions' => 90, 'key_events' => 5.5],
            ['source' => 'facebook', 'medium' => 'paid', 'sessions' => 40, 'engaged_sessions' => 5, 'key_events' => 2.0],
        ])
        ->and($figures->totals($website, CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-11')))
        ->toBe(['sessions' => 0, 'new_users' => 0, 'page_views' => 0, 'engaged_sessions' => 0, 'engagement_rate' => null, 'key_events' => 0.0, 'days' => 0]);
});
