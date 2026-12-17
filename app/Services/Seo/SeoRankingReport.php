<?php

namespace App\Services\Seo;

use App\Models\SeoCompetitor;
use App\Models\SeoCompetitorRanking;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Where a project's keywords rank now, how that changed over the last
 * week, how many sit in each band of the results, per keyword group, and
 * how the client's site compares with its competitors on the same
 * keywords (each site's latest imported position per keyword).
 */
class SeoRankingReport
{
    /**
     * Band => [label, from, to].
     *
     * @var array<string, array{0: string, 1: int, 2: int}>
     */
    public const array Bands = [
        'top_3' => ['Top 3', 1, 3],
        'top_10' => ['4–10', 4, 10],
        'top_20' => ['11–20', 11, 20],
        'top_50' => ['21–50', 21, 50],
        'top_100' => ['51–100', 51, 100],
    ];

    /**
     * Each active keyword's latest position, or the latest on or before a
     * day when one is given (a past month's close in a client report).
     *
     * @return Collection<int, array{keyword_id: int, keyword: string, group: ?string, location: string, device: string, position: ?float, previous: ?float, change: ?float, best: ?float, date: ?string, url: ?string, competitors: array<int, ?float>}>
     */
    public function keywords(SeoProject $project, ?CarbonInterface $asOf = null): Collection
    {
        $keywords = $project->keywords()->where('is_active', true)->orderBy('keyword')->get();
        $rankings = SeoRanking::query()
            ->whereIn('seo_keyword_id', $keywords->modelKeys())
            ->when($asOf !== null, fn ($query) => $query->whereDate('date', '<=', $asOf->toDateString()))
            ->orderBy('date')
            ->orderBy('id')
            ->get()
            ->groupBy('seo_keyword_id');
        $rivals = $this->competitorPositions($keywords->modelKeys(), $asOf);

        return $keywords->map(function (SeoKeyword $keyword) use ($rankings, $rivals): array {
            /** @var Collection<int, SeoRanking> $history */
            $history = $rankings[$keyword->getKey()] ?? collect();
            $latest = $history->last();
            $previous = $latest === null ? null : $history->filter(fn (SeoRanking $ranking): bool => $ranking->date->lte($latest->date->copy()->subDays(7)))->last();
            $positions = $history->pluck('position')->filter(fn (?float $position): bool => $position !== null);

            return [
                'keyword_id' => $keyword->getKey(),
                'keyword' => $keyword->keyword,
                'group' => $keyword->group,
                'location' => $keyword->location,
                'device' => $keyword->device->getLabel(),
                'position' => $latest?->position,
                'previous' => $previous?->position,
                'change' => $latest?->position !== null && $previous?->position !== null ? round($previous->position - $latest->position, 1) : null,
                'best' => $positions->isEmpty() ? null : (float) $positions->min(),
                'date' => $latest?->date->toDateString(),
                'url' => $latest?->url,
                'competitors' => $rivals[$keyword->getKey()] ?? [],
            ];
        })->values();
    }

    /**
     * Keywords, ranking keywords, top 3, top 10 and the average position of
     * those ranking, per group (null: keywords in no group), largest first.
     *
     * @param  Collection<int, array<string, mixed>>  $keywords
     * @return Collection<int, array{group: ?string, keywords: int, ranking: int, top_3: int, top_10: int, average: ?float}>
     */
    public function groups(Collection $keywords): Collection
    {
        return $keywords
            ->groupBy(fn (array $keyword): string => (string) $keyword['group'])
            ->map(fn (Collection $rows, string $group): array => ['group' => $group === '' ? null : $group, ...$this->standing($rows->pluck('position'))])
            ->sortByDesc('keywords')
            ->values();
    }

    /**
     * The client's site and each competitor on the tracked keywords: how
     * many each ranks for, in the top 3 and top 10, its average position,
     * and for a competitor the keywords where it ranks above the client.
     *
     * @param  Collection<int, array<string, mixed>>  $keywords
     * @return list<array{competitor_id: ?int, label: string, keywords: int, ranking: int, top_3: int, top_10: int, average: ?float, ahead: ?int}>
     */
    public function competition(SeoProject $project, Collection $keywords): array
    {
        $rows = [['competitor_id' => null, 'label' => $project->domain.' (this site)', ...$this->standing($keywords->pluck('position')), 'ahead' => null]];

        foreach ($project->competitors()->orderBy('domain')->get() as $competitor) {
            /** @var SeoCompetitor $competitor */
            $positions = $keywords->map(fn (array $keyword): ?float => $keyword['competitors'][$competitor->getKey()] ?? null);
            $ahead = $keywords->filter(function (array $keyword) use ($competitor): bool {
                $theirs = $keyword['competitors'][$competitor->getKey()] ?? null;

                return $theirs !== null && ($keyword['position'] === null || round($theirs) < round($keyword['position']));
            })->count();

            $rows[] = ['competitor_id' => $competitor->getKey(), 'label' => $competitor->label(), ...$this->standing($positions), 'ahead' => $ahead];
        }

        return $rows;
    }

    /**
     * @param  Collection<int, ?float>  $positions
     * @return array{keywords: int, ranking: int, top_3: int, top_10: int, average: ?float}
     */
    private function standing(Collection $positions): array
    {
        $ranking = $positions->filter(fn (?float $position): bool => $position !== null)->map(fn (float $position): int => (int) round($position));

        return [
            'keywords' => $positions->count(),
            'ranking' => $ranking->count(),
            'top_3' => $ranking->filter(fn (int $position): bool => $position <= 3)->count(),
            'top_10' => $ranking->filter(fn (int $position): bool => $position <= 10)->count(),
            'average' => $ranking->isEmpty() ? null : round($ranking->avg(), 1),
        ];
    }

    /**
     * Each competitor's latest position per keyword, on or before a day
     * when one is given.
     *
     * @param  list<int>  $keywordIds
     * @return array<int, array<int, ?float>> keyword ID => competitor ID => position
     */
    private function competitorPositions(array $keywordIds, ?CarbonInterface $asOf): array
    {
        $positions = [];

        if ($keywordIds === []) {
            return $positions;
        }

        $rankings = SeoCompetitorRanking::query()
            ->whereIn('seo_keyword_id', $keywordIds)
            ->when($asOf !== null, fn ($query) => $query->whereDate('date', '<=', $asOf->toDateString()))
            ->orderBy('date')
            ->orderBy('id')
            ->get(['seo_competitor_id', 'seo_keyword_id', 'position']);

        foreach ($rankings as $ranking) {
            $positions[$ranking->seo_keyword_id][$ranking->seo_competitor_id] = $ranking->position;
        }

        return $positions;
    }

    /**
     * Keywords per band of their latest position, rounded (Search Console
     * reports averages such as 10.6), plus those not ranking.
     *
     * @param  Collection<int, array<string, mixed>>  $keywords
     * @return array<string, int>
     */
    public function bands(Collection $keywords): array
    {
        $bands = array_fill_keys([...array_keys(self::Bands), 'not_ranking'], 0);

        foreach ($keywords as $keyword) {
            $position = $keyword['position'] === null ? null : (int) round($keyword['position']);
            $band = collect(self::Bands)->search(fn (array $band): bool => $position !== null && $position >= $band[1] && $position <= $band[2]);
            $bands[$band === false ? 'not_ranking' : $band]++;
        }

        return $bands;
    }
}
