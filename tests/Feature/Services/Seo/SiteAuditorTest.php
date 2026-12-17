<?php

use App\Enums\SeoAuditStatus;
use App\Jobs\RunSeoAudit;
use App\Models\AuditLog;
use App\Models\SeoAudit;
use App\Models\SeoAuditPage;
use App\Models\SeoProject;
use App\Models\User;
use App\Services\Seo\SeoProjects;
use App\Services\Seo\SiteAuditor;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['fynnhub.seo.audit_delay_ms' => 0]);
    $this->user = User::factory()->admin()->create();
    $this->project = SeoProject::factory()->create(['domain' => 'acme.test', 'start_url' => 'https://www.acme.test/']);
});

/**
 * A page with every on-page check passed unless overridden, describing
 * the business in structured data; its description follows its title, so
 * pages do not share one.
 *
 * @param  array{title?: ?string, description?: ?string, h1?: int, canonical?: bool, robots?: string, words?: int, images?: string, links?: list<string>, jsonld?: list<string>}  $overrides
 */
function seoPage(array $overrides = []): string
{
    $page = [...['title' => 'Home loans with low interest rates', 'h1' => 1, 'canonical' => true, 'robots' => '', 'words' => 300, 'images' => '<img src="a.png" alt="A house">', 'links' => [], 'jsonld' => ['{"@context": "https://schema.org", "@type": "FinancialService", "name": "Acme Finance"}']], ...$overrides];
    $page['description'] = array_key_exists('description', $overrides) ? $overrides['description'] : "All about {$page['title']}.";
    $head = ($page['title'] === null ? '' : "<title>{$page['title']}</title>")
        .($page['description'] === null ? '' : "<meta name=\"description\" content=\"{$page['description']}\">")
        .($page['canonical'] ? '<link rel="canonical" href="https://www.acme.test/">' : '')
        .($page['robots'] === '' ? '' : "<meta name=\"robots\" content=\"{$page['robots']}\">")
        .implode('', array_map(fn (string $json): string => "<script type=\"application/ld+json\">{$json}</script>", $page['jsonld']));
    $body = str_repeat('<h1>Heading</h1>', $page['h1'])
        .'<p>'.trim(str_repeat('word ', $page['words'])).'</p>'
        .$page['images']
        .implode('', array_map(fn (string $href): string => "<a href=\"{$href}\">link</a>", $page['links']));

    return "<!DOCTYPE html><html><head>{$head}</head><body>{$body}<script>var hidden = 'not counted';</script></body></html>";
}

function htmlResponse(string $html): mixed
{
    return Http::response($html, 200, ['Content-Type' => 'text/html; charset=utf-8']);
}

/**
 * Run an audit of the project against faked responses.
 *
 * @param  array<string, mixed>  $responses  URL pattern => response
 */
function auditSite(array $responses, int $maxPages = 50): SeoAudit
{
    Http::fake([
        'www.acme.test/robots.txt' => Http::response('', 404),
        'www.acme.test/sitemap.xml' => Http::response('', 404),
        ...$responses,
        '*' => Http::response('Not found', 404),
    ]);
    Http::preventStrayRequests();

    $audit = test()->project->audits()->create(['status' => SeoAuditStatus::Queued, 'max_pages' => $maxPages, 'requested_by_user_id' => test()->user->id]);
    app(SiteAuditor::class)->run($audit);

    return $audit->fresh();
}

/**
 * @return list<string>
 */
function issueCodes(SeoAudit $audit, string $url): array
{
    return array_column((array) $audit->pages()->where('url', $url)->sole()->issues, 'code');
}

it('crawls the site from its home page, staying on its domain', function () {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(seoPage(['links' => ['/loans', 'https://acme.test/about#team', 'https://other.test/', 'mailto:hi@acme.test', '#top', 'tel:123']])),
        'www.acme.test/loans' => htmlResponse(seoPage(['title' => 'Loan products at Acme Finance', 'links' => ['/', 'contact']])),
        'acme.test/about' => htmlResponse(seoPage(['title' => 'About the Acme Finance team'])),
        'www.acme.test/contact' => htmlResponse(seoPage(['title' => 'Contact Acme Finance today'])),
    ]);

    expect($audit)
        ->status->toBe(SeoAuditStatus::Completed)
        ->pages_checked->toBe(4)
        ->score->toBe(100)
        ->and($audit->pages()->pluck('url')->all())->toEqualCanonicalizing([
            'https://www.acme.test/',
            'https://www.acme.test/loans',
            'https://acme.test/about',
            'https://www.acme.test/contact',
        ]);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'other.test'));
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('User-Agent', config('fynnhub.seo.user_agent')));
    expect(AuditLog::query()->where('action', 'seo_audit.completed')->exists())->toBeTrue();
});

it('stops at the page limit', function () {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(seoPage(['links' => ['/a', '/b', '/c']])),
        'www.acme.test/*' => htmlResponse(seoPage()),
    ], maxPages: 2);

    expect($audit->pages_checked)->toBe(2);
});

it('finds each on-page problem', function (array $page, string $code, string $message) {
    $audit = auditSite(['www.acme.test/' => htmlResponse(seoPage($page))]);
    $issue = collect($audit->pages()->sole()->issues)->firstWhere('code', $code);

    expect($issue)->not->toBeNull()
        ->and($issue['message'])->toBe($message)
        ->and($audit->summary)->toHaveKey($code);
})->with([
    'no title' => [['title' => null], 'missing_title', 'Has no title.'],
    'long title' => [['title' => str_repeat('a', 61)], 'title_too_long', 'Title is 61 characters; search results show about 60.'],
    'short title' => [['title' => 'Home'], 'title_too_short', 'Title is only 4 characters.'],
    'no description' => [['description' => null], 'missing_description', 'Has no meta description.'],
    'long description' => [['description' => str_repeat('d', 161)], 'description_too_long', 'Meta description is 161 characters; search results show about 160.'],
    'no H1' => [['h1' => 0], 'missing_h1', 'Has no H1 heading.'],
    'two H1' => [['h1' => 2], 'multiple_h1', 'Has 2 H1 headings.'],
    'noindex' => [['robots' => 'noindex, follow'], 'noindex', 'Asks search engines not to index it.'],
    'no canonical' => [['canonical' => false], 'missing_canonical', 'Has no canonical link.'],
    'thin content' => [['words' => 120], 'thin_content', 'Has only 121 words of text.'],
    'images without alt' => [['images' => '<img src="a.png"><img src="b.png" alt=" "><img src="c.png" alt="ok">'], 'images_without_alt', '2 images have no alt text.'],
]);

it('passes a page at the limits of each check', function (array $page) {
    $audit = auditSite(['www.acme.test/' => htmlResponse(seoPage($page))]);

    expect($audit->pages()->sole()->issues)->toBe([]);
})->with([
    'longest title, description and fewest words' => [['title' => str_repeat('a', 60), 'description' => str_repeat('d', 160), 'words' => 249]],
    'shortest title' => [['title' => str_repeat('a', 15)]],
]);

it('counts the words of the text only, in any script', function () {
    $audit = auditSite(['www.acme.test/' => htmlResponse('<html><head><title>गृह ऋण की जानकारी यहाँ</title><style>.a{}</style></head><body><p>गृह ऋण ब्याज दर 8.5%</p><noscript>skip me</noscript></body></html>')]);

    expect($audit->pages()->sole()->word_count)->toBe(5);
});

it('flags pages that are not served over HTTPS', function () {
    $this->project->update(['start_url' => 'http://www.acme.test/']);

    $audit = auditSite(['www.acme.test/' => htmlResponse(seoPage())]);

    expect(issueCodes($audit, 'http://www.acme.test/'))->toBe(['not_https']);
});

it('records errors and redirects, following a redirect only within the site', function () {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(seoPage(['links' => ['/old', '/gone', '/away', '/broken']])),
        'www.acme.test/old' => Http::response('', 301, ['Location' => '/new']),
        'www.acme.test/new' => htmlResponse(seoPage(['title' => 'The new page of Acme Finance'])),
        'www.acme.test/away' => Http::response('', 302, ['Location' => 'https://elsewhere.test/']),
        'www.acme.test/broken' => Http::response('Error', 500),
    ]);

    expect(issueCodes($audit, 'https://www.acme.test/old'))->toBe(['redirect'])
        ->and($audit->pages()->where('url', 'https://www.acme.test/old')->sole()->redirect_to)->toBe('https://www.acme.test/new')
        ->and($audit->pages()->where('url', 'https://www.acme.test/new')->exists())->toBeTrue()
        ->and(issueCodes($audit, 'https://www.acme.test/away'))->toBe(['redirect'])
        ->and(issueCodes($audit, 'https://www.acme.test/broken'))->toBe(['http_error'])
        ->and(issueCodes($audit, 'https://www.acme.test/gone'))->toBe(['http_error']);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'elsewhere.test'));
});

it('does not follow links a page marks nofollow', function () {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(str_replace('<a href="/private">', '<a rel="nofollow" href="/private">', seoPage(['links' => ['/private', '/public']]))),
        'www.acme.test/public' => htmlResponse(seoPage(['robots' => 'nofollow', 'links' => ['/hidden']])),
    ]);

    expect($audit->pages()->pluck('url')->all())->toEqualCanonicalizing(['https://www.acme.test/', 'https://www.acme.test/public']);
});

it('honours robots.txt rules for every crawler, alone or grouped', function () {
    $audit = auditSite([
        'www.acme.test/robots.txt' => Http::response("User-agent: Googlebot\nDisallow: /google-only\n\nUser-agent: *\nUser-agent: bingbot\nDisallow: /admin # staff\nDisallow:\n\nUser-agent: bingbot\nUser-agent: *\nDisallow: /private\n"),
        'www.acme.test/' => htmlResponse(seoPage(['links' => ['/admin/login', '/private/x', '/google-only', '/blog']])),
        'www.acme.test/*' => htmlResponse(seoPage()),
    ]);

    expect($audit->pages()->pluck('url')->all())->toEqualCanonicalizing(['https://www.acme.test/', 'https://www.acme.test/google-only', 'https://www.acme.test/blog']);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/admin') || str_contains($request->url(), '/private'));
});

it('also checks the pages listed in the sitemap, on the site only', function () {
    $audit = auditSite([
        'www.acme.test/sitemap.xml' => Http::response('<sitemapindex><sitemap><loc>https://www.acme.test/pages.xml</loc></sitemap><sitemap><loc>https://cdn.other.test/x.xml</loc></sitemap></sitemapindex>'),
        'www.acme.test/pages.xml' => Http::response('<urlset><url><loc> https://www.acme.test/landing?utm=1&amp;x=2 </loc></url><url><loc>https://other.test/page</loc></url></urlset>'),
        'www.acme.test/' => htmlResponse(seoPage()),
        'www.acme.test/landing*' => htmlResponse(seoPage(['title' => 'Landing page of Acme Finance'])),
    ]);

    expect($audit->pages()->pluck('url')->all())->toEqualCanonicalizing(['https://www.acme.test/', 'https://www.acme.test/landing?utm=1&x=2']);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'other.test'));
});

it('flags titles and descriptions shared by several pages', function () {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(seoPage(['links' => ['/a', '/b']])),
        'www.acme.test/a' => htmlResponse(seoPage(['title' => 'HOME LOANS WITH LOW INTEREST RATES', 'description' => 'Unique a'])),
        'www.acme.test/b' => htmlResponse(seoPage(['title' => 'Another page of Acme Finance', 'description' => 'Unique b'])),
    ]);

    expect(issueCodes($audit, 'https://www.acme.test/'))->toBe(['duplicate_title'])
        ->and(issueCodes($audit, 'https://www.acme.test/a'))->toBe(['duplicate_title'])
        ->and(issueCodes($audit, 'https://www.acme.test/b'))->toBe([])
        ->and($audit->summary)->toBe(['duplicate_title' => 2])
        ->and($audit->issues_count)->toBe(2);
});

it('scores the site by the average issues per page', function () {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(seoPage(['links' => ['/a', '/b']])),
        'www.acme.test/a' => htmlResponse(seoPage(['title' => null, 'description' => null, 'h1' => 0, 'canonical' => false, 'words' => 10, 'images' => '<img src="x">'])),
        'www.acme.test/b' => htmlResponse(seoPage(['title' => 'Page b of Acme Finance', 'canonical' => false, 'h1' => 0])),
    ]);

    // Page penalties: 0; 10 + 3 + 3 + 1 + 1 + 3 = 21; 3 + 1 = 4. Average 25 / 3 of 30 points.
    expect($audit->score)->toBe(72);
});

it('scores a site whose only page fails', function () {
    $audit = auditSite(['www.acme.test/' => Http::response('Error', 503)]);

    expect($audit->score)->toBe(67);
});

it('refuses to audit an address FynnHub may not call', function () {
    config(['fynnhub.integrations.allow_private_hosts' => false]);
    $project = SeoProject::factory()->create(['domain' => '10.0.0.5', 'start_url' => 'http://10.0.0.5/']);
    Queue::fake();

    expect(fn () => app(SeoProjects::class)->requestAudit($project, $this->user))->toThrow(ValidationException::class);
    Queue::assertNothingPushed();

    Http::fake();
    $audit = $project->audits()->create(['status' => SeoAuditStatus::Queued, 'max_pages' => 10]);
    app(SiteAuditor::class)->run($audit);

    expect($audit->fresh())->status->toBe(SeoAuditStatus::Failed)->error->not->toBeNull();
    Http::assertNothingSent();
});

it('runs one audit of a site at a time, on the long-running queue', function () {
    Queue::fake();
    config(['fynnhub.seo.audit_max_pages' => 40]);

    $audit = app(SeoProjects::class)->requestAudit($this->project, $this->user, maxPages: 500);

    expect($audit)->status->toBe(SeoAuditStatus::Queued)->max_pages->toBe(40)->requested_by_user_id->toBe($this->user->id);
    Queue::assertPushedOn('sync', RunSeoAudit::class, fn (RunSeoAudit $job): bool => $job->seoAuditId === $audit->id);
    expect(fn () => app(SeoProjects::class)->requestAudit($this->project, $this->user))->toThrow(ValidationException::class, 'already running');

    $audit->forceFill(['status' => SeoAuditStatus::Completed])->save();

    expect(app(SeoProjects::class)->requestAudit($this->project, $this->user)->max_pages)->toBe(40);
});

it('marks an audit that stopped as failed, keeping a finished one', function () {
    $audit = $this->project->audits()->create(['status' => SeoAuditStatus::Running, 'max_pages' => 10]);
    $done = $this->project->audits()->create(['status' => SeoAuditStatus::Completed, 'max_pages' => 10]);

    (new RunSeoAudit($audit->id))->failed(new RuntimeException('Timed out'));
    (new RunSeoAudit($done->id))->failed(new RuntimeException('Timed out'));

    expect($audit->fresh())->status->toBe(SeoAuditStatus::Failed)->error->toBe('The audit stopped: Timed out')
        ->and($done->fresh()->status)->toBe(SeoAuditStatus::Completed);
});

it('does not run an audit twice', function () {
    Http::fake();
    $audit = $this->project->audits()->create(['status' => SeoAuditStatus::Queued, 'max_pages' => 10]);
    $audit->forceFill(['status' => SeoAuditStatus::Completed, 'score' => 90])->save();
    SeoAuditPage::query()->create(['seo_audit_id' => $audit->id, 'url' => 'https://www.acme.test/', 'issues' => [], 'issues_count' => 0]);

    app(SiteAuditor::class)->run($audit);

    expect($audit->fresh()->score)->toBe(90)->and($audit->pages()->count())->toBe(1);
    Http::assertNothingSent();
});

it('reads the structured data of each page and flags blocks that cannot be used', function () {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(seoPage(['links' => ['/faq'], 'jsonld' => [
            '{"@context": "https://schema.org", "@graph": [{"@type": "WebSite", "name": "Acme"}, {"@type": ["BankOrCreditUnion", "LocalBusiness"], "name": "Acme Finance"}]}',
            '{"@context": "https://schema.org", "@type": "BreadcrumbList", "itemListElement": [], }',
        ]])),
        'www.acme.test/faq' => htmlResponse(seoPage(['title' => 'Questions about Acme loans', 'jsonld' => ['[{"@type": "FAQPage"}, {"name": "No type here"}, {"@type": " "}]']])),
    ]);
    $home = $audit->pages()->where('url', 'https://www.acme.test/')->sole();
    $faq = $audit->pages()->where('url', 'https://www.acme.test/faq')->sole();

    expect($home->structured_data_types)->toBe(['WebSite', 'BankOrCreditUnion', 'LocalBusiness'])
        ->and(collect($home->issues)->pluck('message', 'code')->all())->toBe(['structured_data_invalid' => '1 structured data blocks (JSON-LD) are not valid JSON.'])
        ->and($faq->structured_data_types)->toBe(['FAQPage'])
        ->and(collect($faq->issues)->pluck('message', 'code')->all())->toBe(['structured_data_without_type' => '2 structured data items have no @type.']);
});

it('asks the home page only to describe the business in structured data', function (array $jsonld, bool $flagged) {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(seoPage(['links' => ['/loans'], 'jsonld' => $jsonld])),
        'www.acme.test/loans' => htmlResponse(seoPage(['title' => 'Loan products at Acme Finance', 'jsonld' => []])),
    ]);

    expect(in_array('no_business_data', issueCodes($audit, 'https://www.acme.test/'), true))->toBe($flagged)
        ->and(issueCodes($audit, 'https://www.acme.test/loans'))->toBe([]);
})->with([
    'none' => [[], true],
    'only the website' => [['{"@type": "WebSite"}'], true],
    'an organization' => [['{"@type": "Organization"}'], false],
    'a kind of business, as a URL' => [['{"@type": "https://schema.org/AutoRepairBusiness"}'], false],
    'a kind of organization' => [['{"@type": "EducationalOrganization"}'], false],
]);

it('names links to pages of the site that do not work, nofollow links included', function () {
    $audit = auditSite([
        'www.acme.test/' => htmlResponse(str_replace('<a href="/old">', '<a rel="nofollow" href="/old">', seoPage(['links' => ['/loans', '/old', 'https://other.test/missing']]))),
        'www.acme.test/loans' => htmlResponse(seoPage(['title' => 'Loan products at Acme Finance', 'links' => ['/gone', '/broken', '/old', '/']])),
        'www.acme.test/broken' => Http::response('Error', 500),
        'www.acme.test/old' => Http::response('Gone', 410),
    ]);
    $message = fn (string $url): ?string => collect($audit->pages()->where('url', $url)->sole()->issues)->firstWhere('code', 'broken_links')['message'] ?? null;

    expect($message('https://www.acme.test/loans'))->toBe('Links to pages that do not work: https://www.acme.test/gone and 2 more.')
        ->and($message('https://www.acme.test/'))->toBe('Links to pages that do not work: https://www.acme.test/old.')
        ->and($audit->pages()->where('url', 'https://www.acme.test/')->sole()->internal_links)->toBe(['https://www.acme.test/loans', 'https://www.acme.test/old'])
        ->and($audit->summary['broken_links'])->toBe(2);
});
