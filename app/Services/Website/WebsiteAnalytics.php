<?php

namespace App\Services\Website;

use App\Enums\WebsiteEventType;
use App\Models\Website;
use App\Models\WebsiteEvent;
use App\Models\WebsiteExperiment;
use App\Models\WebsiteExperimentExposure;
use App\Models\WebsiteFunnel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * Reports on what visitors did on a website between two instants (from
 * inclusive, until exclusive, both UTC): traffic, where sessions came from,
 * calls to action, forms and their abandonment, funnels, and A/B
 * experiment results with a two-proportion z-test.
 */
class WebsiteAnalytics
{
    /**
     * @return array{visitors: int, sessions: int, page_views: int, form_submissions: int}
     */
    public function totals(Website $website, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $row = $this->events($website, $from, $until)
            ->selectRaw('count(distinct visitor_id) as visitors, count(distinct session_id) as sessions')
            ->selectRaw('sum(case when event = ? then 1 else 0 end) as page_views', [WebsiteEventType::PageView->value])
            ->selectRaw('sum(case when event = ? then 1 else 0 end) as form_submissions', [WebsiteEventType::FormSubmit->value])
            ->toBase()
            ->first();

        return [
            'visitors' => (int) ($row->visitors ?? 0),
            'sessions' => (int) ($row->sessions ?? 0),
            'page_views' => (int) ($row->page_views ?? 0),
            'form_submissions' => (int) ($row->form_submissions ?? 0),
        ];
    }

    /**
     * Sessions by where they came from: the campaign of their first page
     * view, else the referring site, else direct; with the sessions that
     * sent a form in the period (conversions) and their share in percent.
     *
     * @return Collection<int, array{source: string, medium: ?string, campaign: ?string, sessions: int, conversions: int, conversion_rate: ?float}>
     */
    public function sources(Website $website, CarbonImmutable $from, CarbonImmutable $until, int $limit = 20): Collection
    {
        return $this->withConversions($this->ofFirstPageViews($website, $from, $until), $website, $from, $until)
            ->selectRaw('utm_source, utm_medium, utm_campaign, case when utm_source is null then referrer_host end as referrer, count(*) as sessions')
            ->groupBy('utm_source', 'utm_medium', 'utm_campaign', 'referrer')
            ->orderByDesc('sessions')->orderBy('utm_source')->orderBy('referrer')->orderBy('utm_campaign')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'source' => $row->utm_source ?? $row->referrer ?? '(direct)',
                'medium' => $row->utm_source === null ? ($row->referrer === null ? null : 'referral') : $row->utm_medium,
                'campaign' => $row->utm_campaign,
                ...$this->conversionFigures($row),
            ]);
    }

    /**
     * Pages where sessions started, with the sessions that sent a form in
     * the period (conversions) and their share in percent.
     *
     * @return Collection<int, array{path: string, sessions: int, conversions: int, conversion_rate: ?float}>
     */
    public function landingPages(Website $website, CarbonImmutable $from, CarbonImmutable $until, int $limit = 20): Collection
    {
        return $this->withConversions($this->ofFirstPageViews($website, $from, $until), $website, $from, $until)
            ->selectRaw('path, count(*) as sessions')
            ->groupBy('path')
            ->orderByDesc('sessions')->orderBy('path')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['path' => (string) $row->path, ...$this->conversionFigures($row)]);
    }

    /**
     * @return Collection<int, array{path: string, views: int, visitors: int}>
     */
    public function pages(Website $website, CarbonImmutable $from, CarbonImmutable $until, int $limit = 20): Collection
    {
        return $this->events($website, $from, $until)
            ->where('event', WebsiteEventType::PageView)
            ->selectRaw('path, count(*) as views, count(distinct visitor_id) as visitors')
            ->groupBy('path')
            ->orderByDesc('views')->orderBy('path')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['path' => (string) $row->path, 'views' => (int) $row->views, 'visitors' => (int) $row->visitors]);
    }

    /**
     * @return Collection<int, array{label: string, clicks: int, visitors: int}>
     */
    public function callsToAction(Website $website, CarbonImmutable $from, CarbonImmutable $until, int $limit = 20): Collection
    {
        return $this->events($website, $from, $until)
            ->where('event', WebsiteEventType::CtaClick)
            ->selectRaw('label, count(*) as clicks, count(distinct visitor_id) as visitors')
            ->groupBy('label')
            ->orderByDesc('clicks')->orderBy('label')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['label' => (string) $row->label, 'clicks' => (int) $row->clicks, 'visitors' => (int) $row->visitors]);
    }

    /**
     * Per form: sessions that started it, sessions that sent it, the rest
     * abandoned, and the fields people stopped at most.
     *
     * @return Collection<int, array{form: string, started: int, submitted: int, abandoned: int, abandonment_rate: ?float, last_fields: array<string, int>}>
     */
    public function forms(Website $website, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        $sessions = fn (WebsiteEventType $type): Collection => $this->events($website, $from, $until)
            ->where('event', $type)
            ->selectRaw('form_key, count(distinct session_id) as sessions')
            ->groupBy('form_key')
            ->toBase()
            ->pluck('sessions', 'form_key');

        $started = $sessions(WebsiteEventType::FormStart);
        $submitted = $sessions(WebsiteEventType::FormSubmit);
        $lastFields = $this->events($website, $from, $until)
            ->where('event', WebsiteEventType::FormAbandon)
            ->whereNotNull('label')
            ->selectRaw('form_key, label, count(*) as times')
            ->groupBy('form_key', 'label')
            ->orderByDesc('times')->orderBy('label')
            ->toBase()
            ->get()
            ->groupBy('form_key');

        return $started->keys()->merge($submitted->keys())->unique()
            ->map(function (string $form) use ($started, $submitted, $lastFields): array {
                $sent = (int) ($submitted[$form] ?? 0);
                $began = max((int) ($started[$form] ?? 0), $sent);

                return [
                    'form' => $form,
                    'started' => $began,
                    'submitted' => $sent,
                    'abandoned' => $began - $sent,
                    'abandonment_rate' => $began === 0 ? null : round(($began - $sent) / $began * 100, 1),
                    'last_fields' => collect($lastFields[$form] ?? [])->take(3)->mapWithKeys(fn (object $row): array => [(string) $row->label => (int) $row->times])->all(),
                ];
            })
            ->sortBy([['started', 'desc'], ['form', 'asc']])
            ->values();
    }

    /**
     * Sessions per device type.
     *
     * @return array<string, int>
     */
    public function devices(Website $website, CarbonImmutable $from, CarbonImmutable $until): array
    {
        return $this->events($website, $from, $until)
            ->selectRaw('device, count(distinct session_id) as sessions')
            ->groupBy('device')
            ->orderByDesc('sessions')->orderBy('device')
            ->toBase()
            ->pluck('sessions', 'device')
            ->map(fn (mixed $sessions): int => (int) $sessions)
            ->all();
    }

    /**
     * Visitors reaching each step, in order: a step counts only after the
     * visitor reached the one before it.
     *
     * @return list<array{label: string, goal: string, visitors: int, from_previous: ?float, from_start: ?float}>
     */
    public function funnel(WebsiteFunnel $funnel, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $definitions = array_values((array) $funnel->steps);
        $steps = array_map(fn (array $step): WebsiteGoal => WebsiteGoal::fromArray($step), $definitions);
        $reached = array_fill(0, count($steps), 0);

        if ($steps !== []) {
            $visitor = null;
            $next = 0;
            $events = $this->events($funnel->website, $from, $until)
                ->whereIn('event', array_unique(array_map(fn (WebsiteGoal $goal): string => $goal->event->value, $steps)))
                ->orderBy('visitor_id')->orderBy('occurred_at')->orderBy('id')
                ->toBase()
                ->select(['visitor_id', 'event', 'path', 'label', 'form_key'])
                ->cursor();

            foreach ($events as $event) {
                if ($event->visitor_id !== $visitor) {
                    $visitor = $event->visitor_id;
                    $next = 0;
                }

                if ($next < count($steps) && $steps[$next]->matches((array) $event)) {
                    $reached[$next]++;
                    $next++;
                }
            }
        }

        return array_map(fn (int $index): array => [
            'label' => (string) ($definitions[$index]['label'] ?? '') ?: $steps[$index]->describe(),
            'goal' => $steps[$index]->describe(),
            'visitors' => $reached[$index],
            'from_previous' => $index === 0 ? null : ($reached[$index - 1] === 0 ? null : round($reached[$index] / $reached[$index - 1] * 100, 1)),
            'from_start' => $index === 0 ? null : ($reached[0] === 0 ? null : round($reached[$index] / $reached[0] * 100, 1)),
        ], array_keys($steps));
    }

    /**
     * Per variant: visitors who saw it, those who then reached the goal, the
     * conversion rate and, against the first variant (the control), the
     * uplift and a two-sided two-proportion z-test. A difference is called
     * significant only below the configured p-value and with enough
     * visitors in both variants.
     *
     * @return list<array{key: string, label: string, visitors: int, conversions: int, rate: ?float, uplift: ?float, p_value: ?float, significant: bool, enough_visitors: bool}>
     */
    public function experiment(WebsiteExperiment $experiment): array
    {
        $goal = new WebsiteGoal($experiment->goal_event, $experiment->goal_value);
        $exposed = $experiment->exposures()->selectRaw('variant_key, count(*) as visitors')->groupBy('variant_key')->toBase()->pluck('visitors', 'variant_key');
        $converted = $experiment->exposures()
            ->whereExists(fn (QueryBuilder $query) => $goal->constrain(
                $query->selectRaw('1')->from('website_events')
                    ->where('website_events.website_id', $experiment->website_id)
                    ->whereColumn('website_events.visitor_id', (new WebsiteExperimentExposure)->qualifyColumn('visitor_id'))
                    ->whereColumn('website_events.occurred_at', '>=', (new WebsiteExperimentExposure)->qualifyColumn('first_seen_at')),
            ))
            ->selectRaw('variant_key, count(*) as visitors')
            ->groupBy('variant_key')
            ->toBase()
            ->pluck('visitors', 'variant_key');

        $minimum = (int) config('fynnhub.website.experiment_min_visitors');
        $threshold = (float) config('fynnhub.website.experiment_significance');
        $variants = array_values((array) $experiment->variants);
        $control = null;
        $results = [];

        foreach ($variants as $index => $variant) {
            $visitors = (int) ($exposed[$variant['key']] ?? 0);
            $conversions = (int) ($converted[$variant['key']] ?? 0);
            $row = [
                'key' => (string) $variant['key'],
                'label' => (string) ($variant['label'] ?? $variant['key']),
                'visitors' => $visitors,
                'conversions' => $conversions,
                'rate' => $visitors === 0 ? null : round($conversions / $visitors * 100, 2),
                'uplift' => null,
                'p_value' => null,
                'significant' => false,
                'enough_visitors' => $visitors >= $minimum,
            ];

            if ($index === 0) {
                $control = $row;
            } elseif ($control !== null) {
                $test = self::twoProportionTest($control['conversions'], $control['visitors'], $conversions, $visitors);
                $row['uplift'] = $control['visitors'] > 0 && $control['conversions'] > 0 && $visitors > 0
                    ? round((($conversions / $visitors) / ($control['conversions'] / $control['visitors']) - 1) * 100, 1)
                    : null;
                $row['p_value'] = $test === null ? null : round($test, 4);
                $row['significant'] = $test !== null && $test < $threshold && $row['enough_visitors'] && $control['enough_visitors'];
            }

            $results[] = $row;
        }

        return $results;
    }

    /**
     * Two-sided p-value of the difference between two conversion rates, or
     * null when it cannot be computed (no visitors, or no variation).
     */
    public static function twoProportionTest(int $controlConversions, int $controlVisitors, int $variantConversions, int $variantVisitors): ?float
    {
        if ($controlVisitors === 0 || $variantVisitors === 0) {
            return null;
        }

        $pooled = ($controlConversions + $variantConversions) / ($controlVisitors + $variantVisitors);
        $error = sqrt($pooled * (1 - $pooled) * (1 / $controlVisitors + 1 / $variantVisitors));

        if ($error == 0.0) {
            return null;
        }

        $z = ($variantConversions / $variantVisitors - $controlConversions / $controlVisitors) / $error;

        return 2 * (1 - self::normalCdf(abs($z)));
    }

    /**
     * Standard normal cumulative distribution (Abramowitz and Stegun 7.1.26,
     * accurate to about 1e-7).
     */
    public static function normalCdf(float $z): float
    {
        $x = abs($z) / M_SQRT2;
        $t = 1 / (1 + 0.3275911 * $x);
        $erf = 1 - (((((1.061405429 * $t - 1.453152027) * $t) + 1.421413741) * $t - 0.284496736) * $t + 0.254829592) * $t * exp(-$x * $x);

        return $z >= 0 ? (1 + $erf) / 2 : (1 - $erf) / 2;
    }

    /**
     * The website's events in the period. MySQL is held to the website and
     * time indexes: left to choose, it reads every event of the organization
     * through the organization index. Other databases ignore the hint.
     *
     * @return Builder<WebsiteEvent>
     */
    private function events(Website $website, CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        return WebsiteEvent::query()
            ->useIndex('website_events_website_id_occurred_at_index, website_events_website_id_event_occurred_at_index')
            ->where('website_id', $website->getKey())
            ->where('occurred_at', '>=', $from->utc())
            ->where('occurred_at', '<', $until->utc());
    }

    /**
     * Join the sessions that sent a form in the period, so a grouped query
     * can count them as conversions.
     *
     * @param  Builder<WebsiteEvent>  $query
     * @return Builder<WebsiteEvent>
     */
    private function withConversions(Builder $query, Website $website, CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        $converted = $this->events($website, $from, $until)
            ->where('event', WebsiteEventType::FormSubmit)
            ->select('session_id')
            ->distinct();

        return $query
            ->leftJoinSub($converted->toBase(), 'converted', 'converted.session_id', '=', 'website_events.session_id')
            ->selectRaw('count(converted.session_id) as conversions');
    }

    /**
     * @return array{sessions: int, conversions: int, conversion_rate: ?float}
     */
    private function conversionFigures(object $row): array
    {
        $sessions = (int) $row->sessions;
        $conversions = (int) $row->conversions;

        return [
            'sessions' => $sessions,
            'conversions' => $conversions,
            'conversion_rate' => $sessions > 0 ? round($conversions / $sessions * 100, 1) : null,
        ];
    }

    /**
     * The first page view of each session in the period, joined by its key so
     * only those events are read.
     *
     * @return Builder<WebsiteEvent>
     */
    private function ofFirstPageViews(Website $website, CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        $firstPageViews = $this->events($website, $from, $until)
            ->where('event', WebsiteEventType::PageView)
            ->selectRaw('min(id) as id')
            ->groupBy('session_id');

        return WebsiteEvent::query()->joinSub($firstPageViews->toBase(), 'first_page_views', 'first_page_views.id', '=', 'website_events.id');
    }
}
