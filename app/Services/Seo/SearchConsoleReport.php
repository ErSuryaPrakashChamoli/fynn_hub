<?php

namespace App\Services\Seo;

use App\Enums\SearchConsoleDimension;
use App\Models\SeoProject;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * An SEO project's imported Google Search figures over a period: clicks,
 * impressions, click-through rate and average position (weighted by
 * impressions, as Search Console averages it), and the queries and pages
 * that drew the most clicks among each day's most clicked.
 */
class SearchConsoleReport
{
    /**
     * The 28 days up to the latest day imported, or null before any import.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function latestPeriod(SeoProject $project, int $days = 28): ?array
    {
        $latest = $project->searchConsoleDays()->max('date');

        if ($latest === null) {
            return null;
        }

        $until = CarbonImmutable::parse((string) $latest)->startOfDay();

        return [$until->subDays($days - 1), $until];
    }

    /**
     * @return array{clicks: int, impressions: int, ctr: ?float, position: ?float, days: int}
     */
    public function totals(SeoProject $project, CarbonInterface $from, CarbonInterface $until): array
    {
        $days = $project->searchConsoleDays()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $until->toDateString())
            ->get(['clicks', 'impressions', 'position']);

        return ['days' => $days->count(), ...$this->summary($days->map(fn ($day): array => ['clicks' => $day->clicks, 'impressions' => $day->impressions, 'position' => $day->position]))];
    }

    /**
     * @return Collection<int, array{value: string, clicks: int, impressions: int, ctr: ?float, position: ?float}>
     */
    public function top(SeoProject $project, SearchConsoleDimension $dimension, CarbonInterface $from, CarbonInterface $until, int $limit = 10): Collection
    {
        return $project->searchConsoleRows()
            ->where('dimension', $dimension)
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $until->toDateString())
            ->get(['value', 'value_hash', 'clicks', 'impressions', 'position'])
            ->groupBy('value_hash')
            ->map(fn (Collection $rows): array => [
                'value' => (string) $rows->first()->value,
                ...$this->summary($rows->map(fn ($row): array => ['clicks' => $row->clicks, 'impressions' => $row->impressions, 'position' => $row->position])),
            ])
            ->sortBy([['clicks', 'desc'], ['impressions', 'desc'], ['value', 'asc']])
            ->take($limit)
            ->values();
    }

    /**
     * @param  Collection<int, array{clicks: int, impressions: int, position: ?float}>  $rows
     * @return array{clicks: int, impressions: int, ctr: ?float, position: ?float}
     */
    private function summary(Collection $rows): array
    {
        $clicks = (int) $rows->sum('clicks');
        $impressions = (int) $rows->sum('impressions');
        $weighted = $rows->filter(fn (array $row): bool => $row['position'] !== null && $row['impressions'] > 0);
        $weight = (int) $weighted->sum('impressions');

        return [
            'clicks' => $clicks,
            'impressions' => $impressions,
            'ctr' => $impressions === 0 ? null : round($clicks / $impressions * 100, 2),
            'position' => $weight === 0 ? null : round($weighted->sum(fn (array $row): float => $row['position'] * $row['impressions']) / $weight, 1),
        ];
    }
}
