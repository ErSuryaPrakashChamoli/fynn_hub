<?php

use App\Enums\PageSpeedStrategy;
use App\Enums\SeoSpeedCheckStatus;
use App\Jobs\RunSeoSpeedCheck;
use App\Models\SeoProject;
use App\Models\SeoSpeedCheck;
use App\Models\User;
use App\Services\Seo\SeoSpeedChecks;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
    config(['fynnhub.seo.pagespeed_key' => 'test-pagespeed-key']);
    $this->user = User::factory()->admin()->create();
    $this->project = SeoProject::factory()->create(['domain' => 'acme.test', 'start_url' => 'https://www.acme.test/']);
});

/**
 * A PageSpeed Insights v5 result in the documented shape, for the page and
 * device asked about, optionally changed.
 *
 * @param  Closure(array<string, mixed>): array<string, mixed>|null  $change
 * @return array<string, mixed>
 */
function pageSpeedResult(string $url, string $strategy, ?Closure $change = null): array
{
    $result = jsonFixture('google/pagespeed_result', ['__URL__' => $url, '__STRATEGY__' => $strategy]);

    return $change === null ? $result : $change($result);
}

it('measures the home page on mobile and desktop, kept with when Google ran it', function () {
    Http::fake(['www.googleapis.com/pagespeedonline/v5/runPagespeed*' => fn (Request $request) => Http::response(pageSpeedResult($request['url'], $request['strategy']))]);

    $checks = app(SeoSpeedChecks::class)->request($this->project, $this->user);

    expect($checks)->toHaveCount(2);
    Http::assertSentCount(2);

    foreach (['mobile', 'desktop'] as $strategy) {
        Http::assertSent(fn (Request $request): bool => $request['url'] === 'https://www.acme.test/'
            && $request['strategy'] === $strategy
            && $request['category'] === 'performance'
            && $request['key'] === 'test-pagespeed-key');
    }

    $mobile = $this->project->latestSpeedCheck(PageSpeedStrategy::Mobile);

    expect($mobile->only(['status', 'performance_score', 'lab_lcp_ms', 'lab_cls', 'lab_tbt_ms', 'lab_fcp_ms', 'lab_speed_index_ms', 'field_scope', 'field_category', 'field_lcp_ms', 'field_inp_ms', 'field_cls', 'error', 'requested_by_user_id']))->toBe([
        'status' => SeoSpeedCheckStatus::Completed,
        'performance_score' => 63,
        'lab_lcp_ms' => 4123,
        'lab_cls' => 0.064,
        'lab_tbt_ms' => 352,
        'lab_fcp_ms' => 1835,
        'lab_speed_index_ms' => 4381,
        'field_scope' => 'page',
        'field_category' => 'AVERAGE',
        'field_lcp_ms' => 2740,
        'field_inp_ms' => 212,
        'field_cls' => 0.04,
        'error' => null,
        'requested_by_user_id' => $this->user->id,
    ])
        ->and($mobile->checked_at->toIso8601String())->toBe('2026-12-14T09:58:12+00:00')
        ->and($this->project->latestSpeedCheck(PageSpeedStrategy::Desktop)->status)->toBe(SeoSpeedCheckStatus::Completed);
});

it('uses the whole site\'s real visits when the page has too few, and none when Google has none', function () {
    $withoutPageVisits = fn (array $result): array => [...$result, 'loadingExperience' => ['id' => $result['id'], 'metrics' => []]];
    Http::fake(['www.googleapis.com/*' => Http::sequence()
        ->push(pageSpeedResult('https://www.acme.test/', 'mobile', $withoutPageVisits))
        ->push(pageSpeedResult('https://www.acme.test/', 'desktop', fn (array $result): array => collect($withoutPageVisits($result))->except('originLoadingExperience')->all())),
    ]);

    app(SeoSpeedChecks::class)->request($this->project, $this->user);

    expect($this->project->latestSpeedCheck(PageSpeedStrategy::Mobile)->only(['field_scope', 'field_category', 'field_lcp_ms', 'field_inp_ms', 'field_cls']))->toBe([
        'field_scope' => 'origin',
        'field_category' => 'AVERAGE',
        'field_lcp_ms' => 3100,
        'field_inp_ms' => 260,
        'field_cls' => 0.07,
    ])
        ->and($this->project->latestSpeedCheck(PageSpeedStrategy::Desktop)->only(['field_scope', 'field_lcp_ms', 'performance_score']))->toBe([
            'field_scope' => null,
            'field_lcp_ms' => null,
            'performance_score' => 63,
        ]);
});

it('keeps why Google did not check the page', function (?string $key, int $status, array $body, string $error) {
    config(['fynnhub.seo.pagespeed_key' => $key]);
    Http::fake(['www.googleapis.com/*' => Http::response($body, $status)]);

    app(SeoSpeedChecks::class)->request($this->project, $this->user);

    expect(SeoSpeedCheck::query()->get())
        ->toHaveCount(2)
        ->each(fn ($check) => $check->status->toBe(SeoSpeedCheckStatus::Failed)->error->toBe($error)->performance_score->toBeNull()->checked_at->not->toBeNull());
})->with([
    'no key, refused for quota (recorded reply)' => [null, 429, fn (): array => jsonFixture('google/pagespeed_quota_without_key'), 'Google refused the check because no PageSpeed API key is set and the shared allowance for checks without one is used up. Ask the administrator to set FLI_PAGESPEED_KEY.'],
    'key over its quota' => ['test-pagespeed-key', 429, fn (): array => jsonFixture('google/pagespeed_quota_without_key'), "The PageSpeed API key has used its quota for now: Quota exceeded for quota metric 'Queries' and limit 'Queries per day' of service 'pagespeedonline.googleapis.com' for consumer 'project_number:583797351490'."],
    'page Google cannot load' => ['test-pagespeed-key', 500, ['error' => ['code' => 500, 'message' => 'Lighthouse returned error: FAILED_DOCUMENT_REQUEST. Lighthouse was unable to reliably load the page you requested.']], 'Google could not load the page: Lighthouse returned error: FAILED_DOCUMENT_REQUEST. Lighthouse was unable to reliably load the page you requested.'],
    'key not valid' => ['test-pagespeed-key', 400, ['error' => ['code' => 400, 'message' => 'API key not valid. Please pass a valid API key.']], 'Google PageSpeed Insights answered 400: API key not valid. Please pass a valid API key.'],
    'answer without a result' => ['test-pagespeed-key', 200, ['kind' => 'pagespeedonline#result'], 'Google PageSpeed Insights answered 200: no message'],
]);

it('keeps the API key and the request address out of a failed check', function () {
    Http::fake(['www.googleapis.com/*' => Http::failedConnection('cURL error 28: Operation timed out after 90001 milliseconds for https://www.googleapis.com/pagespeedonline/v5/runPagespeed?url=https%3A%2F%2Fwww.acme.test%2F&key=test-pagespeed-key')]);

    app(SeoSpeedChecks::class)->request($this->project, $this->user);

    expect($this->project->latestSpeedCheck(PageSpeedStrategy::Mobile)->error)->toBe('Could not reach Google PageSpeed Insights: cURL error 28: Operation timed out after 90001 milliseconds');

    $stuck = SeoSpeedCheck::factory()->create(['seo_project_id' => $this->project->id, 'status' => SeoSpeedCheckStatus::Queued, 'checked_at' => null]);
    (new RunSeoSpeedCheck($stuck->id))->failed(new RuntimeException('Request failed: key=test-pagespeed-key'));

    expect($stuck->fresh())->status->toBe(SeoSpeedCheckStatus::Failed)->error->toBe('The check stopped: Request failed: key=REDACTED');
});

it('does not queue a second check while one is waiting, nor check a private address', function () {
    Http::fake();
    SeoSpeedCheck::factory()->create(['seo_project_id' => $this->project->id, 'status' => SeoSpeedCheckStatus::Queued, 'checked_at' => null, 'created_at' => now()->subMinutes(20)]);

    expect(fn () => app(SeoSpeedChecks::class)->request($this->project, $this->user))
        ->toThrow(ValidationException::class, 'A speed check of this site is already waiting.');

    config(['fynnhub.integrations.allow_private_hosts' => false]);
    $private = SeoProject::factory()->create(['domain' => 'router.test', 'start_url' => 'https://192.168.1.1/']);

    expect(fn () => app(SeoSpeedChecks::class)->request($private, $this->user))->toThrow(ValidationException::class);

    expect(SeoSpeedCheck::query()->count())->toBe(1);
    Http::assertNothingSent();
});

it('is due a scheduled check once nothing waits and nothing completed within the interval', function (?array $last, bool $isDue) {
    config(['fynnhub.seo.speed_check_every_days' => 7]);

    if ($last !== null) {
        SeoSpeedCheck::factory()->create(['seo_project_id' => $this->project->id, 'status' => $last[0], 'created_at' => now()->subDays($last[1])]);
    }

    expect(app(SeoSpeedChecks::class)->isDue($this->project))->toBe($isDue);
})->with([
    'never checked' => [null, true],
    'checked 3 days ago' => [[SeoSpeedCheckStatus::Completed, 3], false],
    'checked 8 days ago' => [[SeoSpeedCheckStatus::Completed, 8], true],
    'failed today' => [[SeoSpeedCheckStatus::Failed, 0], true],
    'waiting' => [[SeoSpeedCheckStatus::Queued, 0], false],
]);
