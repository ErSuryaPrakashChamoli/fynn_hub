<?php

use App\Enums\ExperimentStatus;
use App\Enums\Plan;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Models\WebsiteExperiment;
use App\Models\WebsiteExperimentExposure;
use App\Services\Website\WebsiteAnalytics;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

const CollectDesktopAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

beforeEach(function () {
    $this->website = Website::factory()->create(['domain' => 'acme.test', 'allowed_origins' => ['http://localhost:3000']]);
});

/**
 * Send events as the snippet's beacon does: a text/plain JSON body.
 *
 * @param  list<array<string, mixed>>  $events
 */
function beacon(array $events, ?string $origin = 'https://www.acme.test', string $userAgent = CollectDesktopAgent, ?string $site = null, ?string $body = null): TestResponse
{
    $server = array_filter(['CONTENT_TYPE' => 'text/plain;charset=UTF-8', 'HTTP_USER_AGENT' => $userAgent, 'HTTP_ORIGIN' => $origin]);

    return test()->call('POST', route('api.v1.collect.store'), server: $server, content: $body ?? json_encode(['site' => $site ?? test()->website->site_key, 'events' => $events]));
}

/**
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function siteEvent(string $type, array $fields = []): array
{
    return ['type' => $type, 'visitor' => 'visitor-0001', 'session' => 'session-0001', 'path' => '/home-loans', ...$fields];
}

it('stores a page view with its campaign, the referring host and the device, and nothing else about the visitor', function () {
    beacon([siteEvent('page_view', [
        'path' => '/home-loans?email=a@b.test#apply',
        'utm' => ['source' => 'google', 'medium' => 'cpc', 'campaign' => 'Home loans Q4', 'content' => 'ad-1', 'term' => 'home loan'],
        'referrer' => 'https://www.google.com/search?q=home+loan',
        'label' => 'ignored on a page view',
    ])], userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile/15E148')->assertNoContent();

    expect(WebsiteEvent::query()->sole())
        ->organization_id->toBe($this->organization->id)
        ->path->toBe('/home-loans')
        ->utm_source->toBe('google')
        ->utm_campaign->toBe('Home loans Q4')
        ->utm_term->toBe('home loan')
        ->referrer_host->toBe('google.com')
        ->device->toBe(WebsiteEvent::DeviceMobile)
        ->label->toBeNull()
        ->and($this->website->fresh()->last_event_at)->not->toBeNull();
});

it('keeps referrers from the site itself out of the sources', function (string $referrer) {
    beacon([siteEvent('page_view', ['referrer' => $referrer])])->assertNoContent();

    expect(WebsiteEvent::query()->sole()->referrer_host)->toBeNull();
})->with(['same host' => 'https://www.acme.test/', 'subdomain' => 'https://blog.acme.test/post', 'not a web address' => 'android-app://com.google']);

it('stores each kind of event and drops the malformed ones', function () {
    beacon([
        siteEvent('cta_click', ['label' => 'Apply now', 'utm' => ['source' => 'not on clicks']]),
        siteEvent('form_start', ['form' => 'Apply-Form']),
        siteEvent('form_submit', ['form' => 'apply-form']),
        siteEvent('form_abandon', ['form' => 'callback', 'label' => 'mobile']),
        siteEvent('cta_click'),
        siteEvent('form_start'),
        siteEvent('form_start', ['form' => '<script>']),
        siteEvent('page_view', ['visitor' => 'short']),
        siteEvent('page_view', ['session' => str_repeat('s', 41)]),
        siteEvent('page_view', ['path' => 'https://evil.test/']),
        siteEvent('page_view', ['path' => '//evil.test/']),
        siteEvent('scroll'),
        'not an event',
    ])->assertNoContent();

    expect(WebsiteEvent::query()->orderBy('id')->get()->map(fn (WebsiteEvent $event): array => [$event->event->value, $event->form_key, $event->label, $event->utm_source])->all())->toBe([
        ['cta_click', null, 'Apply now', null],
        ['form_start', 'apply-form', null, null],
        ['form_submit', 'apply-form', null, null],
        ['form_abandon', 'callback', 'mobile', null],
    ]);
});

it('accepts events from the site\'s subdomains and listed origins', function (string $origin) {
    beacon([siteEvent('page_view')], origin: $origin)->assertNoContent();

    expect(WebsiteEvent::query()->count())->toBe(1);
})->with(['the domain' => 'https://acme.test', 'a subdomain' => 'https://shop.acme.test', 'a listed origin' => 'http://localhost:3000']);

it('refuses events the site may not report', function (Closure $arrange, ?string $origin) {
    $arrange();

    beacon([siteEvent('page_view')], origin: $origin)->assertForbidden();

    expect(WebsiteEvent::query()->count())->toBe(0);
})->with([
    'another site' => [fn () => null, 'https://evil.test'],
    'a lookalike domain' => [fn () => null, 'https://notacme.test'],
    'plain HTTP' => [fn () => null, 'http://www.acme.test'],
    'no origin' => [fn () => null, null],
    'an inactive site' => [fn () => test()->website->update(['is_active' => false]), 'https://www.acme.test'],
    'a suspended organization' => [fn () => test()->organization->update(['status' => 'suspended']), 'https://www.acme.test'],
    'a plan without website analytics' => [fn () => test()->organization->update(['plan' => Plan::Trial]), 'https://www.acme.test'],
]);

it('refuses an unknown site key', function () {
    beacon([siteEvent('page_view')], site: 'site_'.str_repeat('x', 24))->assertForbidden();
});

it('refuses a malformed batch', function (?string $body, int $status) {
    beacon([], body: $body)->assertStatus($status);

    expect(WebsiteEvent::query()->count())->toBe(0);
})->with([
    'not JSON' => ['site=abc', 422],
    'no events' => [fn () => json_encode(['site' => test()->website->site_key, 'events' => []]), 422],
    'more than 20 events' => [fn () => json_encode(['site' => test()->website->site_key, 'events' => array_fill(0, 21, siteEvent('page_view'))]), 422],
    'events not a list' => [fn () => json_encode(['site' => test()->website->site_key, 'events' => ['a' => siteEvent('page_view')]]), 422],
    'no site key' => [fn () => json_encode(['events' => [siteEvent('page_view')]]), 422],
    'over 32 KB' => [fn () => json_encode(['site' => test()->website->site_key, 'events' => [siteEvent('page_view', ['padding' => str_repeat('x', 33_000)])]]), 413],
]);

it('ignores bots', function () {
    beacon([siteEvent('page_view')], userAgent: 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)')->assertNoContent();

    expect(WebsiteEvent::query()->count())->toBe(0);
});

it('records the variant a visitor first saw in a running experiment', function () {
    $experiment = WebsiteExperiment::factory()->running()->create(['website_id' => $this->website->id, 'key' => 'hero']);
    WebsiteExperiment::factory()->create(['website_id' => $this->website->id, 'key' => 'draft-test']);

    beacon([
        siteEvent('experiment_view', ['experiment' => 'hero', 'variant' => 'b']),
        siteEvent('experiment_view', ['experiment' => 'hero', 'variant' => 'b']),
        siteEvent('experiment_view', ['experiment' => 'hero', 'variant' => 'z']),
        siteEvent('experiment_view', ['experiment' => 'draft-test', 'variant' => 'a']),
        siteEvent('experiment_view', ['experiment' => 'missing', 'variant' => 'a']),
    ])->assertNoContent();
    beacon([siteEvent('experiment_view', ['experiment' => 'hero', 'variant' => 'a'])])->assertNoContent();

    expect(WebsiteExperimentExposure::query()->sole())
        ->website_experiment_id->toBe($experiment->id)
        ->visitor_id->toBe('visitor-0001')
        ->variant_key->toBe('b')
        ->and(WebsiteEvent::query()->count())->toBe(3);
});

it('limits how often one address can report', function () {
    config(['fynnhub.website.collect_rate_per_minute' => 2]);

    beacon([siteEvent('page_view')])->assertNoContent();
    beacon([siteEvent('page_view')])->assertNoContent();
    beacon([siteEvent('page_view')])->assertTooManyRequests();
});

it('serves the snippet with the site\'s key, endpoint and running experiments', function () {
    WebsiteExperiment::factory()->running()->create(['website_id' => $this->website->id, 'key' => 'hero', 'variants' => [['key' => 'a', 'label' => 'Control', 'weight' => 30], ['key' => 'b', 'label' => 'New', 'weight' => 70]]]);
    WebsiteExperiment::factory()->create(['website_id' => $this->website->id, 'key' => 'not-started']);
    WebsiteExperiment::factory()->create(['website_id' => $this->website->id, 'key' => 'finished', 'status' => ExperimentStatus::Stopped]);

    $response = $this->get(route('api.v1.collect.script', ['siteKey' => $this->website->site_key]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
        ->assertHeader('Cache-Control', 'max-age=300, public');

    $script = $response->getContent();
    preg_match('/\}\)\((\{.*\})\);\s*$/s', $script, $match);

    expect(json_decode($match[1], true))->toBe([
        'site' => $this->website->site_key,
        'endpoint' => route('api.v1.collect.store'),
        'experiments' => [['key' => 'hero', 'variants' => [['key' => 'a', 'weight' => 30], ['key' => 'b', 'weight' => 70]]]],
    ])->and($script)->not->toContain('__FLI_CONFIG__')->toContain('sendBeacon');
});

it('serves no snippet for a site that may not report', function (Closure $arrange) {
    $arrange();

    $this->get(route('api.v1.collect.script', ['siteKey' => $this->website->site_key]))->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
})->with([
    'inactive' => [fn () => test()->website->update(['is_active' => false])],
    'plan without website analytics' => [fn () => test()->organization->update(['plan' => Plan::Trial])],
]);

it('keeps the order of a batch\'s events, so only goals reached after seeing an experiment count', function () {
    $experiment = WebsiteExperiment::factory()->running()->create(['website_id' => $this->website->id, 'key' => 'hero', 'goal_event' => 'page_view', 'goal_value' => '/thank-you']);

    beacon([
        siteEvent('page_view', ['path' => '/thank-you']),
        siteEvent('experiment_view', ['path' => '/thank-you', 'experiment' => 'hero', 'variant' => 'a']),
        siteEvent('page_view', ['visitor' => 'visitor-0002', 'path' => '/landing']),
        siteEvent('experiment_view', ['visitor' => 'visitor-0002', 'path' => '/landing', 'experiment' => 'hero', 'variant' => 'a']),
        siteEvent('page_view', ['visitor' => 'visitor-0002', 'path' => '/thank-you']),
    ])->assertNoContent();

    $times = WebsiteEvent::query()->orderBy('id')->pluck('occurred_at');

    expect($times->map(fn ($time): string => $time->format('u'))->unique()->count())->toBe(5)
        ->and(app(WebsiteAnalytics::class)->experiment($experiment)[0])->toMatchArray(['visitors' => 2, 'conversions' => 1]);
});
