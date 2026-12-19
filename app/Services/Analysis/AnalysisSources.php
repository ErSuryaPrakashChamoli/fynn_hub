<?php

namespace App\Services\Analysis;

use App\Enums\AdPlatform;
use App\Enums\AnalysisKind;
use App\Enums\PageSpeedStrategy;
use App\Enums\ReportDimension;
use App\Enums\ReportMetric;
use App\Enums\SearchConsoleDimension;
use App\Enums\SeoAuditStatus;
use App\Enums\SeoSpeedCheckStatus;
use App\Models\CustomReport;
use App\Models\PublicationInsight;
use App\Models\SeoAudit;
use App\Models\SeoProject;
use App\Models\SocialAccount;
use App\Models\Workspace;
use App\Services\Ads\AdPerformanceReport;
use App\Services\Reports\CustomReportBuilder;
use App\Services\Reports\ReportFilters;
use App\Services\Seo\SearchConsoleReport;
use App\Services\Seo\SeoRankingReport;
use App\Services\Seo\SiteAuditor;
use App\Services\Social\SocialInsights;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Collects the figures an analysis is drafted from, out of the same
 * reports the screens show. Only totals per campaign, keyword, page, post
 * or report row are taken: never a lead, a contact or an employee.
 */
class AnalysisSources
{
    /**
     * The most rows of a table sent and kept. A table cut short says so.
     */
    public const int MaxRows = 60;

    public function __construct(
        private SeoRankingReport $rankings,
        private SearchConsoleReport $searchConsole,
        private AdPerformanceReport $ads,
        private SocialInsights $social,
        private CustomReportBuilder $reports,
    ) {}

    /**
     * An SEO project now: its latest finished audit and speed checks, its
     * keywords beside its competitors, and the latest 28 days of Search
     * Console.
     */
    public function seo(SeoProject $project): AnalysisFigures
    {
        $keywords = $this->rankings->keywords($project);
        $period = $this->searchConsole->latestPeriod($project);

        return new AnalysisFigures(
            AnalysisKind::Seo,
            $this->title('SEO', $project->name),
            $project->workspace,
            $project,
            $this->tables([
                $this->audit($project),
                $this->speed($project),
                $this->keywords($keywords),
                $keywords->isEmpty() || ! $project->competitors()->exists() ? null : $this->table(
                    'Competitors on the same keywords',
                    ['Site', 'Keywords ranking', 'In the top 3', 'In the top 10', 'Average position', 'Keywords where it ranks above this site'],
                    collect($this->rankings->competition($project, $keywords))->map(fn (array $row): array => [$row['label'], $row['ranking'], $row['top_3'], $row['top_10'], $row['average'], $row['ahead']]),
                ),
                ...($period === null ? [] : $this->searches($project, ...$period)),
            ]),
        );
    }

    /**
     * A client's paid campaigns over some days, beside the totals of as
     * many days before.
     */
    public function ads(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $until, ?AdPlatform $platform = null): AnalysisFigures
    {
        $days = (int) $from->startOfDay()->diffInDays($until->startOfDay()) + 1;
        $campaigns = $this->ads->campaigns($from, $until, $workspace->getKey(), $platform);
        $before = $this->ads->totals($this->ads->campaigns($from->subDays($days), $from->subDay(), $workspace->getKey(), $platform))->keyBy('currency');
        $money = fn (?float $amount, string $currency): ?string => $amount === null ? null : $currency.' '.number_format($amount, 2);

        return new AnalysisFigures(
            AnalysisKind::Ads,
            $this->title('Paid campaigns', $workspace->name),
            $workspace,
            null,
            $this->tables([
                $this->table(
                    $before->isEmpty() ? "Totals (no spend on record in the {$days} days before)" : "Totals, with the {$days} days before",
                    ['Days', 'Spend', 'Clicks', 'Leads', 'Qualified leads', 'Cost per lead', 'Cost per qualified lead'],
                    $this->ads->totals($campaigns)->flatMap(fn (array $total): array => array_map(fn (array $row): array => [
                        $row[0],
                        $money($row[1]['spend'], $total['currency']),
                        $row[1]['clicks'],
                        $row[1]['leads'],
                        $row[1]['qualified'],
                        $money($row[1]['cpl'], $total['currency']),
                        $money($row[1]['cpql'], $total['currency']),
                    ], array_values(array_filter([['These days', $total], $before->has($total['currency']) ? ['The days before', $before[$total['currency']]] : null])))),
                ),
                $this->table(
                    'Campaigns, the largest spend first',
                    ['Campaign', 'Platform', 'Spend', 'Impressions', 'Clicks', 'Click rate %', 'Cost per click', 'Leads', 'Qualified leads', 'Cost per lead', 'Cost per qualified lead'],
                    $campaigns->map(fn (array $row): array => [
                        $row['campaign'], $row['platform'], $money($row['spend'], $row['currency']), $row['impressions'], $row['clicks'], $row['ctr'],
                        $money($row['cpc'], $row['currency']), $row['leads'], $row['qualified'], $money($row['cpl'], $row['currency']), $money($row['cpql'], $row['currency']),
                    ]),
                ),
            ]),
            $from,
            $until,
        );
    }

    /**
     * The posts an account published over some days, newest first, with
     * what each one was and its figures.
     */
    public function posts(SocialAccount $account, CarbonImmutable $from, CarbonImmutable $until): AnalysisFigures
    {
        $summary = $this->social->accountSummary($account, $from, $until);
        $posts = $this->social->posts($account, $from, $until)->reverse()->values();

        return new AnalysisFigures(
            AnalysisKind::Posts,
            $this->title("{$account->platform->getLabel()} posts", $account->name),
            $account->workspace,
            $account,
            $posts->whereNotNull('insight')->isEmpty() ? [] : $this->tables([
                $this->table(
                    'The account',
                    ['Followers', 'Change in followers', 'Posts', 'Posts with figures', 'Reach', 'Views', 'Engagements', 'Average engagements per post'],
                    collect([[$summary['followers'], $summary['followers_change'], $summary['posts'], $summary['measured'], $summary['reach'], $summary['views'], $summary['engagements'], $summary['average_engagement']]]),
                ),
                $this->table(
                    'Posts, the newest first (— is a figure not known)',
                    ['Published', 'Format', 'Title', 'Text', 'Reach', 'Views', 'Likes', 'Comments', 'Shares', 'Saves', 'Clicks'],
                    $posts->map(fn (array $post): array => [
                        CarbonImmutable::instance($post['publication']->published_at)->setTimezone(TenantContext::timezone())->format('D d M Y, H:i'),
                        $post['publication']->contentItem?->format->getLabel(),
                        $post['publication']->contentItem?->title,
                        mb_strimwidth(trim((string) ($post['publication']->payload['text'] ?? '')), 0, 160, '…'),
                        ...array_map(fn (string $name): ?int => $post['insight']?->{$name}, PublicationInsight::Figures),
                    ]),
                ),
            ]),
            $from->startOfDay(),
            $until->startOfDay(),
        );
    }

    /**
     * A custom report as its screen shows it, with the leads it is narrowed
     * to in words. One that groups by employee is refused: people's names
     * and results are not sent.
     *
     * @throws ValidationException
     */
    public function leads(CustomReport $report, ReportFilters $filters, string $narrowedTo): AnalysisFigures
    {
        if (in_array(ReportDimension::Employee, $report->dimensionList(), true)) {
            throw ValidationException::withMessages(['dimension' => 'A report grouped by employee is not sent to the AI. Group it by something else first.']);
        }

        $workspace = $this->workspaceOf($filters);
        $result = $this->reports->run($report, $filters);
        $dimensions = count($report->dimensionList());
        $metrics = $report->metricList();
        $currency = TenantContext::currency();
        $row = fn (array $cells): array => [
            ...array_slice($cells, 0, $dimensions),
            ...array_map(fn (ReportMetric $metric, int $index): string => $metric->format($cells[$dimensions + $index], $currency), $metrics, array_keys($metrics)),
        ];

        return new AnalysisFigures(
            AnalysisKind::Leads,
            $this->title('Leads', $report->name),
            $workspace,
            $report,
            $result['rows'] === [] ? [] : $this->tables([
                $this->table("Leads received ({$narrowedTo})", $result['columns'], collect($result['rows'])->map($row)),
                $this->table('Totals of every row', $result['columns'], collect([$row($result['totals'])])),
            ]),
            $filters->from,
            $filters->until->startOfDay(),
        );
    }

    /**
     * Whose figures a report over these filters shows: the client it is
     * narrowed to, or the only one the member sees; null when it covers
     * every client and the member sees them all.
     *
     * @throws ValidationException
     */
    private function workspaceOf(ReportFilters $filters): ?Workspace
    {
        $visible = TenantContext::workspaceIds();
        $id = $filters->workspaceId ?? ($visible !== null && count($visible) === 1 ? (int) array_values($visible)[0] : null);

        if ($id === null && $visible === null) {
            return null;
        }

        $workspace = $id === null || ($visible !== null && ! in_array($id, $visible, true)) ? null : Workspace::query()->find($id);

        return $workspace ?? throw ValidationException::withMessages(['workspaceId' => 'Narrow the report to one of your clients first.']);
    }

    /**
     * @return array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}|null
     */
    private function audit(SeoProject $project): ?array
    {
        $audit = $project->audits()->where('status', SeoAuditStatus::Completed)->latest('id')->first();

        if (! $audit instanceof SeoAudit) {
            return null;
        }

        $problems = collect((array) $audit->summary)
            ->filter(fn (mixed $pages, string $code): bool => isset(SiteAuditor::Issues[$code]))
            ->sortDesc()
            ->map(fn (mixed $pages, string $code): array => [ucfirst(str_replace('_', ' ', $code)), SiteAuditor::Issues[$code][0], (int) $pages]);

        return $this->table(
            "Site audit of {$audit->finished_at?->format('d M Y')}: score {$audit->score} of 100, {$audit->pages_checked} pages checked",
            ['Problem', 'Severity', 'Pages'],
            $problems->isEmpty() ? collect([['None found', null, null]]) : $problems,
        );
    }

    /**
     * @return array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}|null
     */
    private function speed(SeoProject $project): ?array
    {
        $checks = collect(PageSpeedStrategy::cases())
            ->map(fn (PageSpeedStrategy $strategy) => $project->latestSpeedCheck($strategy, SeoSpeedCheckStatus::Completed))
            ->filter();

        return $checks->isEmpty() ? null : $this->table(
            'Speed of the home page (Google PageSpeed Insights)',
            ['Device', 'Checked', 'Score of 100', 'Largest paint ms', 'Layout shift', 'Blocking time ms'],
            $checks->map(fn ($check): array => [$check->strategy->getLabel(), $check->checked_at?->format('d M Y'), $check->performance_score, $check->lab_lcp_ms, $check->lab_cls, $check->lab_tbt_ms]),
        );
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $keywords
     * @return array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}|null
     */
    private function keywords(Collection $keywords): ?array
    {
        return $keywords->isEmpty() ? null : $this->table(
            'Tracked keywords, the best placed first (— is not ranking)',
            ['Keyword', 'Group', 'Position', 'A week before', 'Best position', 'As of', 'Page'],
            $keywords
                ->sortBy(fn (array $keyword): float => $keyword['position'] ?? INF)
                ->map(fn (array $keyword): array => [$keyword['keyword'], $keyword['group'], $keyword['position'], $keyword['previous'], $keyword['best'], $keyword['date'], $keyword['url']]),
        );
    }

    /**
     * @return list<array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}>
     */
    private function searches(SeoProject $project, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $period = $from->format('d M Y').' – '.$until->format('d M Y');
        $totals = $this->searchConsole->totals($project, $from, $until);
        $figures = fn (array $row): array => [$row['clicks'], $row['impressions'], $row['ctr'], $row['position']];
        $top = fn (string $heading, string $column, SearchConsoleDimension $dimension): array => $this->table(
            $heading,
            [$column, 'Clicks', 'Impressions', 'Click rate %', 'Average position'],
            $this->searchConsole->top($project, $dimension, $from, $until, 25)->map(fn (array $row): array => [$row['value'], ...$figures($row)]),
        );

        return [
            $this->table("Google Search, {$period}", ['Clicks', 'Impressions', 'Click rate %', 'Average position'], collect([$figures($totals)])),
            $top("Most clicked searches, {$period}", 'Search', SearchConsoleDimension::Query),
            $top("Most clicked pages, {$period}", 'Page', SearchConsoleDimension::Page),
        ];
    }

    /**
     * @param  list<string>  $columns
     * @param  Collection<array-key, list<string|int|float|null>>  $rows
     * @return array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}
     */
    private function table(string $heading, array $columns, Collection $rows): array
    {
        return [
            'heading' => $rows->count() > self::MaxRows ? "{$heading} (the first ".self::MaxRows." of {$rows->count()})" : $heading,
            'columns' => $columns,
            'rows' => $rows->take(self::MaxRows)->values()->all(),
        ];
    }

    /**
     * The tables that have rows.
     *
     * @param  list<array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}|null>  $tables
     * @return list<array{heading: string, columns: list<string>, rows: list<list<string|int|float|null>>}>
     */
    private function tables(array $tables): array
    {
        return array_values(array_filter($tables, fn (?array $table): bool => $table !== null && $table['rows'] !== []));
    }

    private function title(string $what, string $name): string
    {
        return mb_strimwidth("{$what}: {$name}", 0, 200, '…');
    }
}
