<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Enums\Plan;
use App\Enums\SearchConsoleDimension;
use App\Jobs\ImportGoogleFigures;
use App\Models\Alert;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Models\SearchConsoleDay;
use App\Models\SearchConsoleRow;
use App\Models\SeoProject;
use App\Services\Google\GoogleAnalyticsImport;
use App\Services\Google\SearchConsoleImport;
use App\Services\Seo\SearchConsoleReport;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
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
    $this->connection = GoogleConnection::factory()->create(['google_email' => 'seo@agency.example', 'access_token' => 'ya29.current']);
    $this->project = SeoProject::factory()->searchConsole($this->connection, 'sc-domain:acme-lending.example')->create(['name' => 'Acme Lending', 'domain' => 'acme-lending.example']);
});

/**
 * Answer Search Console's queries: the days asked for, then each day's
 * queries and pages, as the fixtures hold them.
 */
function searchConsoleAnswers(?Closure $dates = null): void
{
    Http::fake(['www.googleapis.com/webmasters/v3/sites/*' => function (Request $request) use ($dates) {
        return match ($request['dimensions']) {
            ['date'] => $dates === null ? Http::response(jsonFixture('google/search_console_dates')) : $dates($request),
            ['query'] => Http::response(jsonFixture('google/search_console_queries')),
            ['page'] => Http::response(jsonFixture('google/search_console_pages')),
        };
    }]);
}

function importSearchConsole(SeoProject $project, string $from = '2026-12-12', string $until = '2026-12-14'): ?int
{
    return app(SearchConsoleImport::class)->import($project->fresh(), CarbonImmutable::parse($from), CarbonImmutable::parse($until));
}

it('reads the project\'s days from its Search Console property, then each day\'s most clicked queries and pages', function () {
    config(['fynnhub.google.search_console_top_rows' => 100]);
    searchConsoleAnswers();

    expect(importSearchConsole($this->project))->toBe(2);

    $sent = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0]);
    expect($sent->map(fn (Request $request): string => $request->method().' '.$request->url())->unique()->all())->toBe(['POST https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aacme-lending.example/searchAnalytics/query'])
        ->and($sent->map(fn (Request $request): array => $request->data())->all())->toBe([
            ['startDate' => '2026-12-12', 'endDate' => '2026-12-14', 'dimensions' => ['date'], 'type' => 'web', 'rowLimit' => 25000],
            ['startDate' => '2026-12-13', 'endDate' => '2026-12-13', 'dimensions' => ['query'], 'type' => 'web', 'rowLimit' => 100],
            ['startDate' => '2026-12-13', 'endDate' => '2026-12-13', 'dimensions' => ['page'], 'type' => 'web', 'rowLimit' => 100],
            ['startDate' => '2026-12-14', 'endDate' => '2026-12-14', 'dimensions' => ['query'], 'type' => 'web', 'rowLimit' => 100],
            ['startDate' => '2026-12-14', 'endDate' => '2026-12-14', 'dimensions' => ['page'], 'type' => 'web', 'rowLimit' => 100],
        ])
        ->and($sent->first()->header('Authorization'))->toBe(['Bearer ya29.current'])
        ->and(SearchConsoleDay::query()->orderBy('date')->get()->map(fn (SearchConsoleDay $day): array => [$day->date->toDateString(), $day->clicks, $day->impressions, $day->position])->all())->toBe([
            ['2026-12-13', 42, 1200, 11.24],
            ['2026-12-14', 38, 800, 9.6],
        ])
        ->and(SearchConsoleRow::query()->orderBy('date')->orderBy('dimension')->orderBy('value')->get()->map(fn (SearchConsoleRow $row): array => [$row->date->toDateString(), $row->dimension, $row->value, $row->value_hash === hash('sha256', $row->value), $row->clicks, $row->impressions, $row->position])->all())->toBe([
            ['2026-12-13', SearchConsoleDimension::Page, 'https://acme-lending.example/personal-loans/', true, 20, 500, 6.3],
            ['2026-12-13', SearchConsoleDimension::Query, 'acme lending', true, 9, 40, 1.1],
            ['2026-12-13', SearchConsoleDimension::Query, 'personal loan', true, 12, 300, 4.2],
            ['2026-12-14', SearchConsoleDimension::Page, 'https://acme-lending.example/personal-loans/', true, 20, 500, 6.3],
            ['2026-12-14', SearchConsoleDimension::Query, 'acme lending', true, 9, 40, 1.1],
            ['2026-12-14', SearchConsoleDimension::Query, 'personal loan', true, 12, 300, 4.2],
        ])
        ->and(SearchConsoleRow::query()->pluck('organization_id')->unique()->all())->toBe([$this->organization->id])
        ->and($this->project->fresh())->search_console_imported_at->toEqual(now())->search_console_last_error->toBeNull()
        ->and(HttpCallLog::query()->pluck('operation')->unique()->all())->toBe(['search_console_query']);
});

it('names a URL-prefix property in the address as Search Console expects', function () {
    $this->project->forceFill(['search_console_site' => 'https://blog.acme-lending.example/'])->save();
    searchConsoleAnswers(fn () => Http::response(['rows' => []]));

    expect(importSearchConsole($this->project))->toBe(0);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.googleapis.com/webmasters/v3/sites/https%3A%2F%2Fblog.acme-lending.example%2F/searchAnalytics/query');
    Http::assertSentCount(1);
});

it('replaces the days it read and keeps the others', function () {
    $keptDay = SearchConsoleDay::factory()->for($this->project, 'project')->create(['date' => '2026-12-11']);
    $keptRow = SearchConsoleRow::factory()->for($this->project, 'project')->create(['date' => '2026-12-11']);
    SearchConsoleDay::factory()->for($this->project, 'project')->create(['date' => '2026-12-12']);
    SearchConsoleRow::factory()->for($this->project, 'project')->create(['date' => '2026-12-12', 'value' => 'gone']);
    $otherProject = SearchConsoleRow::factory()->create(['date' => '2026-12-13']);
    searchConsoleAnswers();

    importSearchConsole($this->project);

    expect($this->project->searchConsoleDays()->pluck('date')->map->toDateString()->sort()->values()->all())->toBe(['2026-12-11', '2026-12-13', '2026-12-14'])
        ->and($this->project->searchConsoleRows()->where('value', 'gone')->exists())->toBeFalse()
        ->and($this->project->searchConsoleRows()->count())->toBe(7)
        ->and($keptDay->fresh())->not->toBeNull()
        ->and($keptRow->fresh())->not->toBeNull()
        ->and($otherProject->fresh())->not->toBeNull();
});

it('leaves out days it did not ask for and rows without a value', function () {
    Http::fake(['www.googleapis.com/webmasters/v3/sites/*' => function (Request $request) {
        return match ($request['dimensions']) {
            ['date'] => Http::response(['rows' => [
                ['keys' => ['2026-12-11'], 'clicks' => 1, 'impressions' => 1, 'ctr' => 1, 'position' => 1],
                ['keys' => ['13 Dec 2026'], 'clicks' => 1, 'impressions' => 1, 'ctr' => 1, 'position' => 1],
                ['keys' => ['2026-12-13T00:00:00Z'], 'clicks' => 1, 'impressions' => 1, 'ctr' => 1, 'position' => 1],
                ['keys' => ['2026-12-13'], 'clicks' => 5, 'impressions' => 50, 'ctr' => 0.1, 'position' => 'n/a'],
                ['keys' => ['2026-12-15'], 'clicks' => 1, 'impressions' => 1, 'ctr' => 1, 'position' => 1],
            ]]),
            default => Http::response(['rows' => [
                ['keys' => [''], 'clicks' => 1, 'impressions' => 1, 'ctr' => 1, 'position' => 1],
                ['keys' => ['loans'], 'clicks' => 2, 'impressions' => 9, 'ctr' => 0.2, 'position' => 3],
            ]]),
        };
    }]);

    expect(importSearchConsole($this->project))->toBe(1)
        ->and(SearchConsoleDay::query()->sole())->date->toDateString()->toBe('2026-12-13')->position->toBeNull()
        ->and(SearchConsoleRow::query()->pluck('value')->all())->toBe(['loans', 'loans']);
    Http::assertSentCount(3);
});

it('reads at most the last 90 days in one import', function () {
    searchConsoleAnswers(fn () => Http::response(['rows' => []]));

    importSearchConsole($this->project, '2026-01-01', '2026-12-14');

    Http::assertSent(fn (Request $request): bool => $request['startDate'] === '2026-09-16' && $request['endDate'] === '2026-12-14');
});

it('keeps why Search Console refused, raises an alert, and keeps the figures it had', function (Closure $dates, Closure $queries, string $reason) {
    $kept = SearchConsoleDay::factory()->for($this->project, 'project')->create(['date' => '2026-12-13']);
    Http::fake(['www.googleapis.com/webmasters/v3/sites/*' => fn (Request $request) => $request['dimensions'] === ['date'] ? $dates() : $queries()]);

    expect(importSearchConsole($this->project))->toBeNull()
        ->and($this->project->fresh())->search_console_last_error->toBe($reason)->search_console_imported_at->toBeNull()
        ->and($kept->fresh())->not->toBeNull()
        ->and(SearchConsoleRow::query()->count())->toBe(0)
        ->and(Alert::query()->sole())
        ->key->toBe('google.search_console.'.$this->project->id)
        ->severity->toBe(AlertSeverity::Warning)
        ->integration->toBe(Integration::Google)
        ->title->toBe('Search Console figures were not imported')
        ->message->toBe('Acme Lending: '.$reason);
})->with([
    'no access to the property' => [fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'User does not have sufficient permission for site \'sc-domain:acme-lending.example\'.'), 403), fn () => Http::response([]), 'The Google account seo@agency.example cannot read the Search Console property sc-domain:acme-lending.example (User does not have sufficient permission for site \'sc-domain:acme-lending.example\'.). Add it as a user in Search Console → Settings → Users and permissions.'],
    'too many queries for a day' => [fn () => Http::response(jsonFixture('google/search_console_dates')), fn () => Http::response(googleApiError(429, 'RESOURCE_EXHAUSTED', 'Quota exceeded.'), 429), 'Search Console could not answer now (429: Quota exceeded.). It is tried again on the next import.'],
    'a query it refused' => [fn () => Http::response(googleApiError(400, 'INVALID_ARGUMENT', 'Invalid dimension.'), 400), fn () => Http::response([]), 'Search Console refused the query (400: Invalid dimension.).'],
]);

it('resolves the alert and clears the reason once an import works again', function () {
    $down = true;
    searchConsoleAnswers(function () use (&$down) {
        return $down ? Http::response(googleApiError(503, 'UNAVAILABLE', 'Backend error.'), 503) : Http::response(jsonFixture('google/search_console_dates'));
    });
    importSearchConsole($this->project);
    $down = false;

    importSearchConsole($this->project);

    expect($this->project->fresh()->search_console_last_error)->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('does nothing for a project without a Search Console property', function () {
    $this->project->forceFill(['search_console_site' => null])->save();
    Http::fake();

    expect(importSearchConsole($this->project))->toBeNull()
        ->and($this->project->fresh()->search_console_last_error)->toBeNull();
    Http::assertNothingSent();
});

it('does not ask Search Console through an account that has not given FLI that access', function () {
    $this->connection->update(['scopes' => ['openid', GoogleConnection::AnalyticsScope]]);
    Http::fake();

    expect(importSearchConsole($this->project))->toBeNull()
        ->and($this->project->fresh()->search_console_last_error)->toBe('The Google account seo@agency.example has not given FLI access to Search Console. Connect it again under Integrations → Google accounts and leave that box ticked.');
    Http::assertNothingSent();
});

it('connects a project to a Search Console property the account can read, and imports its last 30 days', function (string $site) {
    Bus::fake([ImportGoogleFigures::class]);
    $project = SeoProject::factory()->create();
    Http::fake(['www.googleapis.com/webmasters/v3/sites/*' => Http::response(['rows' => []])]);

    app(SearchConsoleImport::class)->connect($project, $this->connection->id, " {$site} ");

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://www.googleapis.com/webmasters/v3/sites/'.rawurlencode($site).'/searchAnalytics/query'
        && $request->data() === ['startDate' => '2026-12-08', 'endDate' => '2026-12-14', 'dimensions' => ['date'], 'type' => 'web', 'rowLimit' => 1]);
    expect($project->fresh())->google_connection_id->toBe($this->connection->id)->search_console_site->toBe($site)->importsSearchConsole()->toBeTrue();
    Bus::assertDispatched(ImportGoogleFigures::class, fn (ImportGoogleFigures $job): bool => $job->kind === ImportGoogleFigures::SearchConsole && $job->id === $project->id && $job->days === 30);
})->with([
    'a domain property' => 'sc-domain:acme-lending.example',
    'a URL-prefix property' => 'https://acme-lending.example/',
    'a URL-prefix property of a folder' => 'http://www.acme-lending.example/loans/',
]);

it('refuses a Google account or property FLI cannot import from, and saves nothing', function (Closure $connection, string $site, Closure $answer, string $field, string $message) {
    Bus::fake([ImportGoogleFigures::class]);
    $project = SeoProject::factory()->create();
    Http::fake(['www.googleapis.com/webmasters/v3/sites/*' => $answer]);

    expect(fn () => app(SearchConsoleImport::class)->connect($project, $connection(), $site))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()[$field] ?? null)->toBe([$message]));

    expect($project->fresh())->google_connection_id->toBeNull()->search_console_site->toBeNull();
    Bus::assertNotDispatched(ImportGoogleFigures::class);
})->with(function (): array {
    $siteMessage = 'Enter the property as Search Console names it: sc-domain:example.com for a domain property, or the address with https:// and a closing slash for a URL-prefix property.';
    $empty = fn () => Http::response(['rows' => []]);

    return [
        'no Google account' => [fn () => null, 'sc-domain:acme-lending.example', $empty, 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
        'another organization\'s account' => [fn () => TenantContext::run(Organization::factory()->create(), fn (): int => GoogleConnection::factory()->create()->id), 'sc-domain:acme-lending.example', $empty, 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
        'an account without Search Console access' => [fn () => GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'ga@agency.example'])->id, 'sc-domain:acme-lending.example', $empty, 'google_connection_id', 'ga@agency.example cannot be used for Search Console: connect it again under Integrations → Google accounts with that box ticked, or choose another.'],
        'a bare domain' => [fn () => GoogleConnection::factory()->create()->id, 'acme-lending.example', $empty, 'search_console_site', $siteMessage],
        'an address without the closing slash' => [fn () => GoogleConnection::factory()->create()->id, 'https://acme-lending.example', $empty, 'search_console_site', $siteMessage],
        'a domain property without a domain' => [fn () => GoogleConnection::factory()->create()->id, 'sc-domain:', $empty, 'search_console_site', $siteMessage],
        'a domain property of an address' => [fn () => GoogleConnection::factory()->create()->id, 'sc-domain:https://acme-lending.example/', $empty, 'search_console_site', $siteMessage],
        'a property the account cannot read' => [fn () => GoogleConnection::factory()->create(['google_email' => 'new@agency.example'])->id, 'sc-domain:acme-lending.example', fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'User does not have sufficient permission.'), 403), 'search_console_site', 'The Google account new@agency.example cannot read the Search Console property sc-domain:acme-lending.example (User does not have sufficient permission.). Add it as a user in Search Console → Settings → Users and permissions.'],
        'Search Console not answering' => [fn () => GoogleConnection::factory()->create()->id, 'sc-domain:acme-lending.example', fn () => Http::response(googleApiError(503, 'UNAVAILABLE', 'Backend Error'), 503), 'search_console_site', 'Search Console could not answer now (503: Backend Error). Try again in a few minutes.'],
    ];
});

it('refuses to connect through a Google sign-in that Google no longer accepts', function () {
    Bus::fake([ImportGoogleFigures::class]);
    $this->connection->forceFill(['access_token_expires_at' => now()->subMinute()])->save();
    $project = SeoProject::factory()->create();
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

    expect(fn () => app(SearchConsoleImport::class)->connect($project, $this->connection->id, 'sc-domain:acme-lending.example'))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()['search_console_site'] ?? null)->toBe(['Google no longer accepts the sign-in of seo@agency.example. Connect it again under Integrations → Google accounts.']));
    expect($project->fresh()->search_console_site)->toBeNull();
    Bus::assertNothingDispatched();
});

it('stops importing a project but keeps its figures, and resolves its alert', function () {
    $day = SearchConsoleDay::factory()->for($this->project, 'project')->create();
    Http::fake(['www.googleapis.com/webmasters/v3/sites/*' => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'No access.'), 403)]);
    importSearchConsole($this->project);

    app(SearchConsoleImport::class)->disconnect($this->project->fresh());

    expect($this->project->fresh())
        ->google_connection_id->toBeNull()
        ->search_console_site->toBeNull()
        ->search_console_last_error->toBeNull()
        ->importsSearchConsole()->toBeFalse()
        ->and($day->fresh())->not->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('lists the properties the account can use, leaving out those it is not verified for and any that is not a website', function () {
    $sites = jsonFixture('google/search_console_sites');
    $sites['siteEntry'][] = ['siteUrl' => 'android-app://com.acme.lending/', 'permissionLevel' => 'siteOwner'];
    Http::fake(['www.googleapis.com/webmasters/v3/sites' => Http::response($sites)]);

    expect(app(SearchConsoleImport::class)->sites($this->connection))->toBe([
        'sites' => [
            'https://blog.acme-lending.example/' => 'https://blog.acme-lending.example/',
            'sc-domain:acme-lending.example' => 'sc-domain:acme-lending.example',
        ],
        'error' => null,
    ]);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer ya29.current'));
});

it('says why the properties could not be listed, and remembers them for five minutes only when listed', function () {
    Http::fake(['www.googleapis.com/webmasters/v3/sites' => Http::sequence()
        ->push(googleApiError(403, 'PERMISSION_DENIED', 'Google Search Console API has not been used in project 1234567890 before or it is disabled.'), 403)
        ->push(jsonFixture('google/search_console_sites'))
        ->push(['siteEntry' => []]),
    ]);
    $import = app(SearchConsoleImport::class);

    expect($import->cachedSites($this->connection))->toBe(['sites' => [], 'error' => 'Search Console did not list the properties: Google Search Console API has not been used in project 1234567890 before or it is disabled.'])
        ->and($import->cachedSites($this->connection)['sites'])->toHaveCount(2)
        ->and($import->cachedSites($this->connection)['sites'])->toHaveCount(2);

    $this->travel(301)->seconds();

    expect($import->cachedSites($this->connection)['sites'])->toBe([]);
    Http::assertSentCount(3);
});

it('imports a project\'s asked days up to yesterday in the organization\'s time zone', function () {
    searchConsoleAnswers(fn () => Http::response(['rows' => []]));

    (new ImportGoogleFigures(ImportGoogleFigures::SearchConsole, $this->project->id, 30))->handle(app(GoogleAnalyticsImport::class), app(SearchConsoleImport::class));
    (new ImportGoogleFigures(ImportGoogleFigures::SearchConsole, 999_999, 30))->handle(app(GoogleAnalyticsImport::class), app(SearchConsoleImport::class));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['startDate'] === '2026-11-17' && $request['endDate'] === '2026-12-16');
    expect($this->project->fresh()->search_console_imported_at)->not->toBeNull();
});

it('imports nightly every project connected to a Search Console property whose plan includes SEO', function () {
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn (): SeoProject => SeoProject::factory()->searchConsole(site: 'sc-domain:trial.example')->create());
    SeoProject::factory()->searchConsole(site: 'sc-domain:paused.example')->create(['is_active' => false]);
    SeoProject::factory()->create();
    SeoProject::factory()->create(['name' => 'Bright Homes SEO', 'google_connection_id' => $this->connection->id]);
    searchConsoleAnswers();

    $this->artisan('fynnhub:google-imports')
        ->expectsOutputToContain('Acme Lending: 2 Search Console days.')
        ->doesntExpectOutputToContain('Bright Homes SEO')
        ->assertSuccessful();

    expect(collect(Http::recorded())->map(fn (array $pair): string => $pair[0]->url())->unique()->all())
        ->toBe(['https://www.googleapis.com/webmasters/v3/sites/sc-domain%3Aacme-lending.example/searchAnalytics/query']);
    Http::assertSent(fn (Request $request): bool => $request['dimensions'] === ['date'] && $request['startDate'] === '2026-12-12' && $request['endDate'] === '2026-12-16');
});

it('says which projects could not be imported', function () {
    Http::fake(['www.googleapis.com/webmasters/v3/sites/*' => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'No access.'), 403)]);

    $this->artisan('fynnhub:google-imports')
        ->expectsOutputToContain('Acme Lending: The Google account seo@agency.example cannot read the Search Console property')
        ->assertSuccessful();
});

it('reports the 28 days up to the latest imported, with position averaged over impressions', function () {
    $project = SeoProject::factory()->create();
    $day = fn (string $date, int $clicks, int $impressions, ?float $position) => SearchConsoleDay::factory()->for($project, 'project')->create(['date' => $date, 'clicks' => $clicks, 'impressions' => $impressions, 'position' => $position]);
    $day('2026-12-14', 30, 1000, 10.0);
    $day('2026-12-01', 10, 3000, 20.0);
    $day('2026-11-17', 5, 100, null);
    $day('2026-11-16', 500, 5000, 1.0);
    SearchConsoleDay::factory()->create(['date' => '2026-12-15']);
    $report = app(SearchConsoleReport::class);

    $period = $report->latestPeriod($project);

    expect(array_map(fn (CarbonImmutable $date): string => $date->toDateString(), $period))->toBe(['2026-11-17', '2026-12-14'])
        ->and($report->totals($project, ...$period))->toBe(['days' => 3, 'clicks' => 45, 'impressions' => 4100, 'ctr' => 1.1, 'position' => 17.5])
        ->and($report->latestPeriod(SeoProject::factory()->create()))->toBeNull()
        ->and($report->totals($project, CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-01-02')))->toBe(['days' => 0, 'clicks' => 0, 'impressions' => 0, 'ctr' => null, 'position' => null]);
});

it('adds up each query or page over the days, most clicked first', function () {
    $project = SeoProject::factory()->create();
    $row = fn (string $date, SearchConsoleDimension $dimension, string $value, int $clicks, int $impressions, float $position) => SearchConsoleRow::factory()->for($project, 'project')->create(['date' => $date, 'dimension' => $dimension, 'value' => $value, 'clicks' => $clicks, 'impressions' => $impressions, 'position' => $position]);
    $row('2026-12-13', SearchConsoleDimension::Query, 'personal loan', 12, 300, 4.0);
    $row('2026-12-14', SearchConsoleDimension::Query, 'personal loan', 8, 100, 8.0);
    $row('2026-12-14', SearchConsoleDimension::Query, 'Personal Loan', 3, 10, 2.0);
    $row('2026-12-14', SearchConsoleDimension::Query, 'acme lending', 20, 40, 1.0);
    $row('2026-12-14', SearchConsoleDimension::Query, 'zero clicks', 0, 90, 30.0);
    $row('2026-12-14', SearchConsoleDimension::Query, 'also zero', 0, 900, 40.0);
    $row('2026-12-10', SearchConsoleDimension::Query, 'before the period', 99, 99, 1.0);
    $row('2026-12-14', SearchConsoleDimension::Page, 'https://acme-lending.example/', 50, 60, 1.0);
    $report = app(SearchConsoleReport::class);

    expect($report->top($project, SearchConsoleDimension::Query, CarbonImmutable::parse('2026-12-11'), CarbonImmutable::parse('2026-12-14'), 4)->all())->toBe([
        ['value' => 'personal loan', 'clicks' => 20, 'impressions' => 400, 'ctr' => 5.0, 'position' => 5.0],
        ['value' => 'acme lending', 'clicks' => 20, 'impressions' => 40, 'ctr' => 50.0, 'position' => 1.0],
        ['value' => 'Personal Loan', 'clicks' => 3, 'impressions' => 10, 'ctr' => 30.0, 'position' => 2.0],
        ['value' => 'also zero', 'clicks' => 0, 'impressions' => 900, 'ctr' => 0.0, 'position' => 40.0],
    ]);
});
