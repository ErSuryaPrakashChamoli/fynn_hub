<?php

namespace App\Services\Seo;

use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Where a project's keywords rank now, how that changed over the last
 * week, and how many sit in each band of the results.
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
     * @return Collection<int, array{keyword_id: int, keyword: string, location: string, device: string, position: ?float, previous: ?float, change: ?float, best: ?float, date: ?string, url: ?string}>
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

        return $keywords->map(function (SeoKeyword $keyword) use ($rankings): array {
            /** @var Collection<int, SeoRanking> $history */
            $history = $rankings[$keyword->getKey()] ?? collect();
            $latest = $history->last();
            $previous = $latest === null ? null : $history->filter(fn (SeoRanking $ranking): bool => $ranking->date->lte($latest->date->copy()->subDays(7)))->last();
            $positions = $history->pluck('position')->filter(fn (?float $position): bool => $position !== null);

            return [
                'keyword_id' => $keyword->getKey(),
                'keyword' => $keyword->keyword,
                'location' => $keyword->location,
                'device' => $keyword->device->getLabel(),
                'position' => $latest?->position,
                'previous' => $previous?->position,
                'change' => $latest?->position !== null && $previous?->position !== null ? round($previous->position - $latest->position, 1) : null,
                'best' => $positions->isEmpty() ? null : (float) $positions->min(),
                'date' => $latest?->date->toDateString(),
                'url' => $latest?->url,
            ];
        })->values();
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
