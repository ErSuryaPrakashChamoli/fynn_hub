<?php

use App\Enums\ExperimentStatus;
use App\Enums\WebsiteEventType;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Models\WebsiteExperiment;
use App\Models\WebsiteExperimentExposure;
use App\Models\WebsiteFunnel;
use App\Services\Website\WebsiteAnalytics;
use App\Services\Website\WebsiteExperiments;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->website = Website::factory()->create(['domain' => 'acme.test']);
    $this->from = CarbonImmutable::parse('2026-12-01 00:00:00');
    $this->until = CarbonImmutable::parse('2026-12-08 00:00:00');
    $this->analytics = app(WebsiteAnalytics::class);
});

/**
 * @param  array<string, mixed>  $fields
 */
function siteVisit(string $visitor, string $type, array $fields = [], string $at = '2026-12-03 10:00:00', ?Website $website = null): WebsiteEvent
{
    return WebsiteEvent::query()->create([
        'website_id' => ($website ?? test()->website)->id,
        'occurred_at' => CarbonImmutable::parse($at),
        'event' => $type,
        'visitor_id' => $visitor,
        'session_id' => $fields['session'] ?? $visitor.'-s1',
        'path' => '/',
        'device' => WebsiteEvent::DeviceDesktop,
        ...collect($fields)->except('session')->all(),
    ]);
}

it('counts visitors, sessions, page views and form submissions in the period only', function () {
    siteVisit('v1', 'page_view');
    siteVisit('v1', 'page_view', ['session' => 'v1-s2']);
    siteVisit('v2', 'page_view');
    siteVisit('v2', 'form_submit', ['form_key' => 'apply']);
    siteVisit('v3', 'page_view', at: '2026-11-30 23:59:59');
    siteVisit('v4', 'page_view', at: '2026-12-08 00:00:00');
    siteVisit('v5', 'page_view', website: Website::factory()->create());

    expect($this->analytics->totals($this->website, $this->from, $this->until))->toBe(['visitors' => 2, 'sessions' => 3, 'page_views' => 3, 'form_submissions' => 1]);
});

it('credits each session to where its first page view came from', function () {
    siteVisit('v1', 'page_view', ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'loans', 'referrer_host' => 'google.com', 'path' => '/loans']);
    siteVisit('v1', 'page_view', ['referrer_host' => 'facebook.com', 'path' => '/apply'], at: '2026-12-03 10:05:00');
    siteVisit('v2', 'page_view', ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'loans', 'path' => '/loans']);
    siteVisit('v3', 'page_view', ['referrer_host' => 'facebook.com', 'path' => '/blog']);
    siteVisit('v4', 'page_view', ['path' => '/']);

    expect($this->analytics->sources($this->website, $this->from, $this->until)->all())->toBe([
        ['source' => 'google', 'medium' => 'cpc', 'campaign' => 'loans', 'sessions' => 2, 'conversions' => 0, 'conversion_rate' => 0.0],
        ['source' => '(direct)', 'medium' => null, 'campaign' => null, 'sessions' => 1, 'conversions' => 0, 'conversion_rate' => 0.0],
        ['source' => 'facebook.com', 'medium' => 'referral', 'campaign' => null, 'sessions' => 1, 'conversions' => 0, 'conversion_rate' => 0.0],
    ])->and($this->analytics->landingPages($this->website, $this->from, $this->until)->first())->toBe(['path' => '/loans', 'sessions' => 2, 'conversions' => 0, 'conversion_rate' => 0.0]);
});

it('gives each landing page and source the sessions that sent a form, matching a funnel from page to form', function () {
    siteVisit('v1', 'page_view', ['path' => '/loans', 'utm_source' => 'google', 'utm_medium' => 'cpc']);
    siteVisit('v1', 'form_start', ['form_key' => 'apply'], at: '2026-12-03 10:01:00');
    siteVisit('v1', 'form_submit', ['form_key' => 'apply'], at: '2026-12-03 10:02:00');
    siteVisit('v1', 'form_submit', ['form_key' => 'callback'], at: '2026-12-03 10:03:00');
    siteVisit('v2', 'page_view', ['path' => '/loans', 'utm_source' => 'google', 'utm_medium' => 'cpc']);
    siteVisit('v3', 'page_view', ['path' => '/loans', 'referrer_host' => 'facebook.com']);
    siteVisit('v3', 'form_submit', ['form_key' => 'apply'], at: '2026-12-03 10:04:00');
    siteVisit('v4', 'page_view', ['path' => '/blog']);
    siteVisit('v4', 'page_view', ['path' => '/loans', 'session' => 'v4-s2'], at: '2026-12-04 09:00:00');
    siteVisit('v4', 'form_submit', ['form_key' => 'apply', 'session' => 'v4-s2'], at: '2026-12-04 09:05:00');
    siteVisit('v5', 'page_view', ['path' => '/blog']);
    siteVisit('v5', 'form_submit', ['form_key' => 'apply'], at: '2026-12-08 00:00:01');
    $funnel = WebsiteFunnel::query()->create(['website_id' => $this->website->id, 'name' => 'Loans to form', 'steps' => [['event' => 'page_view', 'value' => '/loans'], ['event' => 'form_submit']]]);

    $pages = $this->analytics->landingPages($this->website, $this->from, $this->until)->keyBy('path');
    $sources = $this->analytics->sources($this->website, $this->from, $this->until)->keyBy('source');

    expect($pages['/loans'])->toBe(['path' => '/loans', 'sessions' => 4, 'conversions' => 3, 'conversion_rate' => 75.0])
        ->and($pages['/blog'])->toBe(['path' => '/blog', 'sessions' => 2, 'conversions' => 0, 'conversion_rate' => 0.0])
        ->and($sources['google'])->toMatchArray(['sessions' => 2, 'conversions' => 1, 'conversion_rate' => 50.0])
        ->and($pages->sum('conversions'))->toBe($sources->sum('conversions'))
        ->and($pages['/loans']['conversions'])->toBe($this->analytics->funnel($funnel, $this->from, $this->until)[1]['visitors']);
});

it('lists pages and calls to action by use', function () {
    siteVisit('v1', 'page_view', ['path' => '/loans']);
    siteVisit('v1', 'page_view', ['path' => '/loans']);
    siteVisit('v2', 'page_view', ['path' => '/loans']);
    siteVisit('v2', 'page_view', ['path' => '/apply']);
    siteVisit('v1', 'cta_click', ['label' => 'Apply now']);
    siteVisit('v1', 'cta_click', ['label' => 'Apply now']);
    siteVisit('v2', 'cta_click', ['label' => 'Call us']);

    expect($this->analytics->pages($this->website, $this->from, $this->until)->all())->toBe([
        ['path' => '/loans', 'views' => 3, 'visitors' => 2],
        ['path' => '/apply', 'views' => 1, 'visitors' => 1],
    ])->and($this->analytics->callsToAction($this->website, $this->from, $this->until)->first())->toBe(['label' => 'Apply now', 'clicks' => 2, 'visitors' => 1]);
});

it('shows how many sessions abandon each form and where they stop', function () {
    foreach (['v1', 'v2', 'v3', 'v4'] as $visitor) {
        siteVisit($visitor, 'form_start', ['form_key' => 'apply']);
    }

    siteVisit('v1', 'form_submit', ['form_key' => 'apply']);
    siteVisit('v2', 'form_abandon', ['form_key' => 'apply', 'label' => 'pan']);
    siteVisit('v3', 'form_abandon', ['form_key' => 'apply', 'label' => 'pan']);
    siteVisit('v4', 'form_abandon', ['form_key' => 'apply', 'label' => 'income']);
    siteVisit('v5', 'form_submit', ['form_key' => 'callback']);

    expect($this->analytics->forms($this->website, $this->from, $this->until)->all())->toBe([
        ['form' => 'apply', 'started' => 4, 'submitted' => 1, 'abandoned' => 3, 'abandonment_rate' => 75.0, 'last_fields' => ['pan' => 2, 'income' => 1]],
        ['form' => 'callback', 'started' => 1, 'submitted' => 1, 'abandoned' => 0, 'abandonment_rate' => 0.0, 'last_fields' => []],
    ]);
});

it('splits sessions by device', function () {
    siteVisit('v1', 'page_view');
    siteVisit('v2', 'page_view', ['device' => WebsiteEvent::DeviceMobile]);
    siteVisit('v3', 'page_view', ['device' => WebsiteEvent::DeviceMobile]);

    expect($this->analytics->devices($this->website, $this->from, $this->until))->toBe(['mobile' => 2, 'desktop' => 1]);
});

it('counts visitors through a funnel\'s steps in order', function () {
    $funnel = WebsiteFunnel::query()->create(['website_id' => $this->website->id, 'name' => 'Apply', 'steps' => [
        ['label' => 'Loan pages', 'event' => 'page_view', 'value' => '/loans/*'],
        ['label' => '', 'event' => 'cta_click', 'value' => 'apply now'],
        ['label' => 'Sent', 'event' => 'form_submit', 'value' => 'Apply'],
    ]]);

    siteVisit('v1', 'page_view', ['path' => '/loans/home'], at: '2026-12-03 10:00:00');
    siteVisit('v1', 'cta_click', ['label' => 'Apply Now'], at: '2026-12-03 10:01:00');
    siteVisit('v1', 'form_submit', ['form_key' => 'apply'], at: '2026-12-03 10:02:00');
    siteVisit('v2', 'cta_click', ['label' => 'Apply now'], at: '2026-12-03 10:00:00');
    siteVisit('v2', 'page_view', ['path' => '/loans/car'], at: '2026-12-03 10:01:00');
    siteVisit('v3', 'page_view', ['path' => '/loans'], at: '2026-12-03 10:00:00');
    siteVisit('v4', 'page_view', ['path' => '/loans/home'], at: '2026-12-03 10:00:00');
    siteVisit('v4', 'cta_click', ['label' => 'Apply now'], at: '2026-12-04 10:00:00');

    expect($this->analytics->funnel($funnel, $this->from, $this->until))->toBe([
        ['label' => 'Loan pages', 'goal' => 'Page view: /loans/*', 'visitors' => 3, 'from_previous' => null, 'from_start' => null],
        ['label' => 'Call-to-action click: apply now', 'goal' => 'Call-to-action click: apply now', 'visitors' => 2, 'from_previous' => 66.7, 'from_start' => 66.7],
        ['label' => 'Sent', 'goal' => 'Form submitted: Apply', 'visitors' => 1, 'from_previous' => 50.0, 'from_start' => 33.3],
    ]);
});

it('matches an exact page with or without its trailing slash', function () {
    $funnel = WebsiteFunnel::query()->create(['website_id' => $this->website->id, 'name' => 'Pricing', 'steps' => [
        ['event' => 'page_view', 'value' => '/pricing'],
        ['event' => 'page_view', 'value' => ''],
    ]]);

    siteVisit('v1', 'page_view', ['path' => '/pricing/'], at: '2026-12-03 10:00:00');
    siteVisit('v1', 'page_view', ['path' => '/anything'], at: '2026-12-03 10:01:00');
    siteVisit('v2', 'page_view', ['path' => '/pricing-old'], at: '2026-12-03 10:00:00');

    expect(array_column($this->analytics->funnel($funnel, $this->from, $this->until), 'visitors'))->toBe([1, 1]);
});

it('compares each variant\'s conversions after the visit with the control\'s', function () {
    $experiment = WebsiteExperiment::factory()->running()->create(['website_id' => $this->website->id, 'goal_event' => WebsiteEventType::FormSubmit, 'goal_value' => 'apply']);
    $expose = fn (string $visitor, string $variant) => WebsiteExperimentExposure::query()->create(['website_experiment_id' => $experiment->id, 'visitor_id' => $visitor, 'variant_key' => $variant, 'first_seen_at' => CarbonImmutable::parse('2026-12-03 10:00:00')]);

    $expose('a1', 'a');
    $expose('a2', 'a');
    $expose('b1', 'b');
    $expose('b2', 'b');
    siteVisit('a1', 'form_submit', ['form_key' => 'apply'], at: '2026-12-03 11:00:00');
    siteVisit('b1', 'form_submit', ['form_key' => 'apply'], at: '2026-12-03 10:00:00');
    siteVisit('b2', 'form_submit', ['form_key' => 'apply'], at: '2026-12-03 11:00:00');
    siteVisit('a2', 'form_submit', ['form_key' => 'apply'], at: '2026-12-03 09:59:59');
    siteVisit('a2', 'form_submit', ['form_key' => 'callback'], at: '2026-12-03 11:00:00');
    siteVisit('a2', 'form_submit', ['form_key' => 'apply'], at: '2026-12-03 11:00:00', website: Website::factory()->create());

    $results = $this->analytics->experiment($experiment);

    expect($results[0])->toMatchArray(['key' => 'a', 'label' => 'Control', 'visitors' => 2, 'conversions' => 1, 'rate' => 50.0, 'uplift' => null, 'p_value' => null, 'significant' => false, 'enough_visitors' => false])
        ->and($results[1])->toMatchArray(['key' => 'b', 'visitors' => 2, 'conversions' => 2, 'rate' => 100.0, 'uplift' => 100.0, 'significant' => false]);
});

it('calls a difference significant only with enough visitors and a small p-value', function () {
    $experiment = WebsiteExperiment::factory()->running()->create(['website_id' => $this->website->id, 'goal_event' => WebsiteEventType::CtaClick, 'goal_value' => 'Apply']);
    $rows = [];
    $events = [];

    foreach (['a' => [1000, 100], 'b' => [1000, 130]] as $variant => [$visitors, $conversions]) {
        for ($index = 0; $index < $visitors; $index++) {
            $visitor = "{$variant}-{$index}";
            $rows[] = ['organization_id' => $this->organization->id, 'website_experiment_id' => $experiment->id, 'visitor_id' => $visitor, 'variant_key' => $variant, 'first_seen_at' => '2026-12-03 10:00:00'];

            if ($index < $conversions) {
                $events[] = ['organization_id' => $this->organization->id, 'website_id' => $this->website->id, 'occurred_at' => '2026-12-03 10:05:00', 'event' => 'cta_click', 'visitor_id' => $visitor, 'session_id' => $visitor, 'path' => '/', 'label' => 'apply', 'device' => 'desktop'];
            }
        }
    }

    foreach (array_chunk($rows, 500) as $chunk) {
        WebsiteExperimentExposure::query()->insert($chunk);
    }

    foreach (array_chunk($events, 500) as $chunk) {
        WebsiteEvent::query()->insert($chunk);
    }

    $variant = $this->analytics->experiment($experiment)[1];

    expect($variant)->toMatchArray(['rate' => 13.0, 'uplift' => 30.0, 'significant' => true])
        ->and($variant['p_value'])->toEqualWithDelta(0.0355, 0.0005);

    config(['fynnhub.website.experiment_min_visitors' => 1001]);

    expect($this->analytics->experiment($experiment)[1]['significant'])->toBeFalse();
});

it('computes the two-proportion test and the normal distribution', function () {
    expect(WebsiteAnalytics::normalCdf(1.96))->toEqualWithDelta(0.975, 0.0001)
        ->and(WebsiteAnalytics::normalCdf(-1.0))->toEqualWithDelta(0.1587, 0.0001)
        ->and(WebsiteAnalytics::normalCdf(0.0))->toEqualWithDelta(0.5, 0.0000001)
        ->and(WebsiteAnalytics::twoProportionTest(50, 500, 50, 500))->toEqualWithDelta(1.0, 0.0001)
        ->and(WebsiteAnalytics::twoProportionTest(0, 0, 5, 10))->toBeNull()
        ->and(WebsiteAnalytics::twoProportionTest(0, 10, 0, 10))->toBeNull();
});

it('checks an experiment\'s definition', function (string $key, array $variants, ?string $goal, string $field) {
    expect(fn () => WebsiteExperiments::check($key, $variants, $goal))->toThrow(ValidationException::class)
        ->and(fn () => WebsiteExperiments::check($key, $variants, $goal))->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));
})->with([
    'key with spaces' => ['Hero test', [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]], 'form_submit', 'key'],
    'one variant' => ['hero', [['key' => 'a', 'weight' => 100]], 'form_submit', 'variants'],
    'six variants' => ['hero', array_map(fn (int $index): array => ['key' => "v{$index}", 'weight' => $index === 0 ? 50 : 10], range(0, 5)), 'form_submit', 'variants'],
    'same keys' => ['hero', [['key' => 'a', 'weight' => 50], ['key' => 'a', 'weight' => 50]], 'form_submit', 'variants'],
    'bad variant key' => ['hero', [['key' => 'A B', 'weight' => 50], ['key' => 'b', 'weight' => 50]], 'form_submit', 'variants'],
    'weights not 100' => ['hero', [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 40]], 'form_submit', 'variants'],
    'zero weight' => ['hero', [['key' => 'a', 'weight' => 100], ['key' => 'b', 'weight' => 0]], 'form_submit', 'variants'],
    'no goal' => ['hero', [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]], null, 'goal_event'],
    'not a goal' => ['hero', [['key' => 'a', 'weight' => 50], ['key' => 'b', 'weight' => 50]], 'experiment_view', 'goal_event'],
]);

it('starts a draft experiment and stops a running one, once', function () {
    $user = User::factory()->admin()->create();
    $experiment = WebsiteExperiment::factory()->create(['website_id' => $this->website->id]);
    $experiments = app(WebsiteExperiments::class);

    expect(fn () => $experiments->stop($experiment, $user))->toThrow(ValidationException::class);

    $experiments->start($experiment, $user);

    expect($experiment->fresh())->status->toBe(ExperimentStatus::Running)->started_at->not->toBeNull()
        ->and(fn () => $experiments->start($experiment, $user))->toThrow(ValidationException::class);

    $experiments->stop($experiment, $user);

    expect($experiment->fresh())->status->toBe(ExperimentStatus::Stopped)->stopped_at->not->toBeNull()
        ->and(AuditLog::query()->whereIn('action', ['website_experiment.started', 'website_experiment.stopped'])->count())->toBe(2);
});

it('does not start an experiment whose definition is broken', function () {
    $experiment = WebsiteExperiment::factory()->create(['website_id' => $this->website->id, 'variants' => [['key' => 'a', 'label' => 'Only', 'weight' => 100]]]);

    expect(fn () => app(WebsiteExperiments::class)->start($experiment, User::factory()->admin()->create()))->toThrow(ValidationException::class)
        ->and($experiment->fresh()->status)->toBe(ExperimentStatus::Draft);
});
