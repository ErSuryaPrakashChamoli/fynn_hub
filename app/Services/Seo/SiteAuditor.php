<?php

namespace App\Services\Seo;

use App\Enums\SeoAuditStatus;
use App\Models\SeoAudit;
use App\Models\SeoAuditPage;
use App\Models\SeoProject;
use App\Services\Audit\AuditLogger;
use App\Support\Security\OutboundUrlGuard;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Crawls a client's site the way a search engine would, from its start
 * page and sitemap, following links on the same domain up to a page limit,
 * honouring robots.txt. Every URL, redirects included, is checked against
 * the outbound URL guard, so an audit never reaches private or internal
 * addresses. Each page gets on-page checks (title, description, headings,
 * canonical, indexing, content, image alt text, speed, structured data in
 * JSON-LD), then titles and descriptions are compared across pages and
 * links to pages of the site that do not work are named. Links to other
 * sites are not followed. A page's issues cost it 10
 * points per error, 3 per warning and 1 per notice; the score is 100 less
 * the pages' average cost as a share of 30 points (about what a page
 * failing every check costs), never below 0.
 */
class SiteAuditor
{
    /**
     * Issue code => [severity, message]; ":value" is filled in per page.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array Issues = [
        'unreachable' => ['error', 'Could not be fetched: :value'],
        'http_error' => ['error', 'Returns HTTP :value.'],
        'redirect' => ['notice', 'Redirects to :value.'],
        'missing_title' => ['error', 'Has no title.'],
        'title_too_long' => ['warning', 'Title is :value characters; search results show about 60.'],
        'title_too_short' => ['warning', 'Title is only :value characters.'],
        'duplicate_title' => ['warning', 'Has the same title as :value other pages.'],
        'missing_description' => ['warning', 'Has no meta description.'],
        'description_too_long' => ['notice', 'Meta description is :value characters; search results show about 160.'],
        'duplicate_description' => ['notice', 'Has the same meta description as :value other pages.'],
        'missing_h1' => ['warning', 'Has no H1 heading.'],
        'multiple_h1' => ['notice', 'Has :value H1 headings.'],
        'noindex' => ['warning', 'Asks search engines not to index it.'],
        'missing_canonical' => ['notice', 'Has no canonical link.'],
        'thin_content' => ['notice', 'Has only :value words of text.'],
        'images_without_alt' => ['warning', ':value images have no alt text.'],
        'not_https' => ['warning', 'Is not served over HTTPS.'],
        'slow' => ['notice', 'Took :value ms to answer.'],
        'structured_data_invalid' => ['error', ':value structured data blocks (JSON-LD) are not valid JSON.'],
        'structured_data_without_type' => ['warning', ':value structured data items have no @type.'],
        'no_business_data' => ['notice', 'The home page does not describe the business in structured data (Organization, LocalBusiness or a kind of them).'],
        'broken_links' => ['warning', 'Links to pages that do not work: :value.'],
    ];

    /**
     * Structured data types that describe the business itself; any type
     * ending in "Organization" or "Business" counts too.
     *
     * @var list<string>
     */
    public const array BusinessTypes = ['Organization', 'Corporation', 'LocalBusiness', 'FinancialService', 'BankOrCreditUnion', 'AccountingService', 'InsuranceAgency', 'ProfessionalService', 'Store', 'NGO'];

    /**
     * Internal links kept per page for the broken-link check.
     */
    private const int MaxLinksPerPage = 200;

    /**
     * @var list<string>
     */
    private array $disallowed = [];

    public function __construct(private AuditLogger $audit) {}

    public function run(SeoAudit $audit): void
    {
        if (! in_array($audit->status, [SeoAuditStatus::Queued, SeoAuditStatus::Running], true)) {
            return;
        }

        $project = $audit->project;
        $audit->pages()->delete();
        $audit->forceFill(['status' => SeoAuditStatus::Running, 'started_at' => now(), 'pages_checked' => 0, 'error' => null])->save();

        if (($problem = OutboundUrlGuard::problem($project->start_url)) !== null) {
            $this->finish($audit, $problem);

            return;
        }

        $this->disallowed = $this->robotsRules($project);
        $queue = array_values(array_unique([$this->normaliseUrl($project->start_url), ...$this->sitemapUrls($project)]));
        $seen = array_fill_keys($queue, true);
        $checked = 0;

        while ($queue !== [] && $checked < $audit->max_pages) {
            $url = array_shift($queue);

            if ($this->isDisallowed($url)) {
                continue;
            }

            if ($checked > 0 && (int) config('fynnhub.seo.audit_delay_ms') > 0) {
                usleep((int) config('fynnhub.seo.audit_delay_ms') * 1000);
            }

            [$page, $links] = $this->check($audit, $project, $url);
            $page->save();
            $checked++;

            foreach ($links as $link) {
                if (! isset($seen[$link])) {
                    $seen[$link] = true;
                    $queue[] = $link;
                }
            }
        }

        $this->compareAcrossPages($audit);
        $this->flagBrokenLinks($audit);
        $this->finish($audit);
    }

    /**
     * Mark an audit that could not run or finish.
     */
    public function fail(SeoAudit $audit, string $error): void
    {
        $this->finish($audit, $error);
    }

    /**
     * Fetch and check one page.
     *
     * @return array{0: SeoAuditPage, 1: list<string>}
     */
    private function check(SeoAudit $audit, SeoProject $project, string $url): array
    {
        $page = new SeoAuditPage(['seo_audit_id' => $audit->getKey(), 'url' => mb_substr($url, 0, 500)]);
        $issues = [];
        $links = [];

        if (($problem = OutboundUrlGuard::problem($url)) !== null) {
            return [$this->withIssues($page, [['unreachable', $problem]]), []];
        }

        $started = hrtime(true);

        try {
            $response = $this->fetch($url);
        } catch (ConnectionException $exception) {
            return [$this->withIssues($page, [['unreachable', Str::limit($exception->getMessage(), 200)]]), []];
        }

        $page->response_ms = (int) round((hrtime(true) - $started) / 1_000_000);
        $page->status_code = $response->status();

        if ($response->redirect()) {
            $target = $this->resolve((string) $response->header('Location'), $url);
            $page->redirect_to = $target === null ? null : mb_substr($target, 0, 500);
            $issues[] = ['redirect', $target ?? 'an invalid address'];

            return [$this->withIssues($page, $issues), $target !== null && $this->isInternal($target, $project) ? [$target] : []];
        }

        if ($response->failed()) {
            return [$this->withIssues($page, [['http_error', (string) $response->status()]]), []];
        }

        if (! str_contains(strtolower((string) $response->header('Content-Type')), 'html')) {
            return [$this->withIssues($page, []), []];
        }

        $html = $response->body();

        if (strlen($html) > (int) config('fynnhub.seo.audit_max_html_kilobytes') * 1024) {
            $html = substr($html, 0, (int) config('fynnhub.seo.audit_max_html_kilobytes') * 1024);
        }

        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);

        $title = trim((string) $xpath->evaluate('string(//title)'));
        $description = trim((string) $xpath->evaluate('string(//meta[translate(@name, "DESCRIPTION", "description")="description"]/@content)'));
        $robots = strtolower((string) $xpath->evaluate('string(//meta[translate(@name, "ROBOTS", "robots")="robots"]/@content)'));
        $canonical = trim((string) $xpath->evaluate('string(//link[translate(@rel, "CANONICAL", "canonical")="canonical"]/@href)'));
        $h1Count = $xpath->query('//h1')?->length ?? 0;
        $imagesWithoutAlt = $xpath->query('//img[not(@alt) or normalize-space(@alt)=""]')?->length ?? 0;
        $structured = $this->structuredData($xpath);

        foreach ($xpath->query('//script|//style|//noscript') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        $words = (int) preg_match_all('/[\p{L}\p{M}\p{N}]+(?:[.\'’-][\p{L}\p{M}\p{N}]+)*/u', html_entity_decode(strip_tags(str_replace('<', ' <', (string) $document->saveHTML($xpath->query('//body')?->item(0) ?? $document)))));

        $page->fill([
            'title' => $title === '' ? null : mb_substr($title, 0, 500),
            'meta_description' => $description === '' ? null : mb_substr($description, 0, 1000),
            'h1_count' => $h1Count,
            'canonical' => $canonical === '' ? null : mb_substr($canonical, 0, 500),
            'noindex' => str_contains($robots, 'noindex') || str_contains(strtolower((string) $response->header('X-Robots-Tag')), 'noindex'),
            'word_count' => $words,
            'images_without_alt' => $imagesWithoutAlt,
            'structured_data_types' => $structured['types'] === [] ? null : $structured['types'],
        ]);

        $titleLength = mb_strlen($title);
        $issues = array_values(array_filter([
            $title === '' ? ['missing_title', ''] : null,
            $titleLength > 60 ? ['title_too_long', (string) $titleLength] : null,
            $title !== '' && $titleLength < 15 ? ['title_too_short', (string) $titleLength] : null,
            $description === '' ? ['missing_description', ''] : null,
            mb_strlen($description) > 160 ? ['description_too_long', (string) mb_strlen($description)] : null,
            $h1Count === 0 ? ['missing_h1', ''] : null,
            $h1Count > 1 ? ['multiple_h1', (string) $h1Count] : null,
            $page->noindex ? ['noindex', ''] : null,
            $canonical === '' ? ['missing_canonical', ''] : null,
            $words < 250 ? ['thin_content', (string) $words] : null,
            $imagesWithoutAlt > 0 ? ['images_without_alt', (string) $imagesWithoutAlt] : null,
            str_starts_with($url, 'http://') ? ['not_https', ''] : null,
            $page->response_ms > 3000 ? ['slow', (string) $page->response_ms] : null,
            $structured['invalid'] > 0 ? ['structured_data_invalid', (string) $structured['invalid']] : null,
            $structured['untyped'] > 0 ? ['structured_data_without_type', (string) $structured['untyped']] : null,
            $this->normaliseUrl($url) === $this->normaliseUrl($project->start_url) && ! $this->describesBusiness($structured['types']) ? ['no_business_data', ''] : null,
        ]));
        $internal = [];

        foreach ($xpath->query('//a[@href]') ?: [] as $anchor) {
            /** @var DOMElement $anchor */
            $target = $this->resolve($anchor->getAttribute('href'), $url);

            if ($target === null || ! $this->isInternal($target, $project)) {
                continue;
            }

            $internal[$target] = true;

            if (! str_contains($robots, 'nofollow') && ! str_contains(strtolower($anchor->getAttribute('rel')), 'nofollow')) {
                $links[] = $target;
            }
        }

        $page->internal_links = $internal === [] ? null : array_slice(array_keys($internal), 0, self::MaxLinksPerPage);

        return [$this->withIssues($page, $issues), array_values(array_unique($links))];
    }

    private function fetch(string $url): Response
    {
        return Http::withUserAgent((string) config('fynnhub.seo.user_agent'))
            ->timeout((int) config('fynnhub.seo.audit_timeout_seconds'))
            ->connectTimeout(5)
            ->withOptions(['allow_redirects' => false])
            ->accept('text/html,application/xhtml+xml')
            ->get($url);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $issues
     */
    private function withIssues(SeoAuditPage $page, array $issues): SeoAuditPage
    {
        $list = array_map(fn (array $issue): array => [
            'code' => $issue[0],
            'severity' => self::Issues[$issue[0]][0],
            'message' => str_replace(':value', $issue[1], self::Issues[$issue[0]][1]),
        ], $issues);

        return $page->fill(['issues' => $list, 'issues_count' => count($list)]);
    }

    /**
     * Titles and descriptions shared by several pages.
     */
    private function compareAcrossPages(SeoAudit $audit): void
    {
        foreach (['title' => 'duplicate_title', 'meta_description' => 'duplicate_description'] as $column => $code) {
            $groups = $audit->pages()->whereNotNull($column)->where('status_code', 200)->get()->groupBy(fn (SeoAuditPage $page): string => mb_strtolower((string) $page->{$column}));

            foreach ($groups as $pages) {
                if ($pages->count() < 2) {
                    continue;
                }

                foreach ($pages as $page) {
                    $issues = [...(array) $page->issues, ['code' => $code, 'severity' => self::Issues[$code][0], 'message' => str_replace(':value', (string) ($pages->count() - 1), self::Issues[$code][1])]];
                    $page->forceFill(['issues' => $issues, 'issues_count' => count($issues)])->save();
                }
            }
        }
    }

    /**
     * The JSON-LD blocks of a page: the types they declare (top-level items
     * and items of an @graph), how many blocks are not valid JSON and how
     * many items have no @type.
     *
     * @return array{types: list<string>, invalid: int, untyped: int}
     */
    private function structuredData(DOMXPath $xpath): array
    {
        $types = [];
        $invalid = 0;
        $untyped = 0;

        foreach ($xpath->query('//script[translate(@type, "APPLICATIONLDJSON", "applicationldjson")="application/ld+json"]') ?: [] as $script) {
            $data = json_decode(trim((string) $script->textContent), true);

            if (! is_array($data)) {
                $invalid++;

                continue;
            }

            $items = array_is_list($data) ? $data : (is_array($data['@graph'] ?? null) ? $data['@graph'] : [$data]);

            foreach ($items as $item) {
                $type = is_array($item) ? ($item['@type'] ?? null) : null;
                $declared = array_values(array_filter(is_array($type) ? $type : [$type], fn (mixed $value): bool => is_string($value) && trim($value) !== ''));

                if ($declared === []) {
                    $untyped++;

                    continue;
                }

                foreach ($declared as $name) {
                    $types[mb_substr(trim($name), 0, 60)] = true;
                }
            }
        }

        return ['types' => array_slice(array_keys($types), 0, 20), 'invalid' => $invalid, 'untyped' => $untyped];
    }

    /**
     * @param  list<string>  $types
     */
    private function describesBusiness(array $types): bool
    {
        foreach ($types as $type) {
            $name = (string) preg_replace('#^.*[/:]#', '', $type);

            if (in_array($name, self::BusinessTypes, true) || str_ends_with($name, 'Organization') || str_ends_with($name, 'Business')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Pages that link to pages of the site that answered with an error or
     * could not be fetched. Only pages the audit reached can be judged.
     */
    private function flagBrokenLinks(SeoAudit $audit): void
    {
        $broken = $audit->pages()
            ->where(fn ($query) => $query->whereNull('status_code')->orWhere('status_code', '>=', 400))
            ->pluck('url')
            ->flip();

        if ($broken->isEmpty()) {
            return;
        }

        foreach ($audit->pages()->whereNotNull('internal_links')->get() as $page) {
            $targets = array_values(array_filter((array) $page->internal_links, fn (string $link): bool => $broken->has($link) && $link !== $page->url));

            if ($targets === []) {
                continue;
            }

            $value = $targets[0].(count($targets) > 1 ? ' and '.(count($targets) - 1).' more' : '');
            $issues = [...(array) $page->issues, ['code' => 'broken_links', 'severity' => self::Issues['broken_links'][0], 'message' => str_replace(':value', $value, self::Issues['broken_links'][1])]];
            $page->forceFill(['issues' => $issues, 'issues_count' => count($issues)])->save();
        }
    }

    private function finish(SeoAudit $audit, ?string $error = null): void
    {
        $pages = $audit->pages()->get(['id', 'issues']);
        $summary = [];
        $penalties = [];

        foreach ($pages as $page) {
            $penalty = 0;

            foreach ((array) $page->issues as $issue) {
                $summary[$issue['code']] = ($summary[$issue['code']] ?? 0) + 1;
                $penalty += match ($issue['severity']) {
                    'error' => 10,
                    'warning' => 3,
                    default => 1,
                };
            }

            $penalties[] = $penalty;
        }

        arsort($summary);

        $audit->forceFill([
            'status' => $error === null ? SeoAuditStatus::Completed : SeoAuditStatus::Failed,
            'error' => $error === null ? null : mb_substr($error, 0, 1000),
            'pages_checked' => $pages->count(),
            'issues_count' => array_sum($summary),
            'summary' => $summary,
            'score' => $penalties === [] ? null : (int) max(0, min(100, round(100 - array_sum($penalties) / count($penalties) * 100 / 30))),
            'finished_at' => now(),
        ])->save();

        $this->audit->log($error === null ? 'seo_audit.completed' : 'seo_audit.failed', "Site audit of {$audit->project->domain}: ".($error ?? "{$pages->count()} pages, score {$audit->score}"), $audit);
    }

    /**
     * Same site: the project's domain, with or without "www.".
     */
    private function isInternal(string $url, SeoProject $project): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return in_array(preg_replace('/^www\./', '', $host), [$project->domain], true);
    }

    /**
     * An absolute http(s) URL without its fragment, or null.
     */
    private function resolve(string $href, string $base): ?string
    {
        $href = trim($href);

        if ($href === '' || str_starts_with($href, '#') || preg_match('/^(mailto|tel|javascript|data):/i', $href) === 1) {
            return null;
        }

        if (preg_match('#^https?://#i', $href) !== 1) {
            $parts = parse_url($base);
            $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '');
            $href = match (true) {
                str_starts_with($href, '//') => ($parts['scheme'] ?? 'https').':'.$href,
                str_starts_with($href, '/') => $origin.$href,
                default => $origin.rtrim(preg_replace('#/[^/]*$#', '/', $parts['path'] ?? '/') ?? '/', '/').'/'.$href,
            };
        }

        return $this->normaliseUrl($href);
    }

    private function normaliseUrl(string $url): string
    {
        $url = (string) preg_replace('/#.*$/', '', $url);
        $parts = parse_url($url);
        $path = $parts['path'] ?? '/';
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }

        $path = implode('/', $segments) ?: '/';

        return strtolower($parts['scheme'] ?? 'https').'://'.strtolower($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '').$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /**
     * Paths robots.txt disallows for every crawler ("User-agent: *", alone
     * or in a group of user agents).
     *
     * @return list<string>
     */
    private function robotsRules(SeoProject $project): array
    {
        try {
            $response = $this->fetch($this->origin($project).'/robots.txt');
        } catch (Throwable) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        $rules = [];
        $applies = false;
        $readingAgents = false;

        foreach (preg_split('/\R/', $response->body()) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*$/', '', $line));

            if (preg_match('/^user-agent:\s*(.+)$/i', $line, $match) === 1) {
                $applies = ($readingAgents && $applies) || trim($match[1]) === '*';
                $readingAgents = true;

                continue;
            }

            if ($line !== '') {
                $readingAgents = false;
            }

            if ($applies && preg_match('/^disallow:\s*(\S*)$/i', $line, $match) === 1 && $match[1] !== '') {
                $rules[] = $match[1];
            }
        }

        return $rules;
    }

    private function isDisallowed(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');

        foreach ($this->disallowed as $rule) {
            if (str_starts_with($path, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Page URLs listed in /sitemap.xml (one level of sitemap indexes).
     *
     * @return list<string>
     */
    private function sitemapUrls(SeoProject $project): array
    {
        $urls = $this->locations($this->origin($project).'/sitemap.xml');
        $pages = [];

        foreach ($urls as $url) {
            if (str_ends_with(strtolower((string) parse_url($url, PHP_URL_PATH)), '.xml')) {
                if (! $this->isInternal($url, $project)) {
                    continue;
                }

                array_push($pages, ...array_slice($this->locations($url), 0, 500));
            } else {
                $pages[] = $url;
            }
        }

        return array_values(array_filter(array_map($this->normaliseUrl(...), $pages), fn (string $url): bool => $this->isInternal($url, $project)));
    }

    /**
     * @return list<string>
     */
    private function locations(string $url): array
    {
        if (OutboundUrlGuard::problem($url) !== null) {
            return [];
        }

        try {
            $response = $this->fetch($url);
        } catch (Throwable) {
            return [];
        }

        if (! $response->successful() || preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $response->body(), $matches) === false) {
            return [];
        }

        return array_slice(array_map(fn (string $location): string => html_entity_decode($location), $matches[1]), 0, 1000);
    }

    private function origin(SeoProject $project): string
    {
        $parts = parse_url($project->start_url);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? $project->domain).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
