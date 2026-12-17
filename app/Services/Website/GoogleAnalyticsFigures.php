<?php

namespace App\Services\Website;

use App\Models\GoogleAnalyticsDay;
use App\Models\Website;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A website's imported GA4 figures over a period of the property's days:
 * totals, and sessions per channel group and per source and medium.
 */
class GoogleAnalyticsFigures
{
    /**
     * @return array{sessions: int, new_users: int, page_views: int, engaged_sessions: int, engagement_rate: ?float, key_events: float, days: int}
     */
    public function totals(Website $website, CarbonInterface $from, CarbonInterface $until): array
    {
        $totals = $this->days($website, $from, $until)
            ->selectRaw('COALESCE(SUM(sessions), 0) as sessions, COALESCE(SUM(new_users), 0) as new_users, COALESCE(SUM(page_views), 0) as page_views, COALESCE(SUM(engaged_sessions), 0) as engaged_sessions, COALESCE(SUM(key_events), 0) as key_events, COUNT(DISTINCT date) as days')
            ->toBase()
            ->first();

        $sessions = (int) ($totals->sessions ?? 0);
        $engaged = (int) ($totals->engaged_sessions ?? 0);

        return [
            'sessions' => $sessions,
            'new_users' => (int) ($totals->new_users ?? 0),
            'page_views' => (int) ($totals->page_views ?? 0),
            'engaged_sessions' => $engaged,
            'engagement_rate' => $sessions === 0 ? null : round($engaged / $sessions * 100, 1),
            'key_events' => round((float) ($totals->key_events ?? 0), 2),
            'days' => (int) ($totals->days ?? 0),
        ];
    }

    /**
     * Sessions, engaged sessions and key events per channel group, most
     * sessions first, with each group's share of all sessions.
     *
     * @return Collection<int, array{channel_group: string, sessions: int, share: ?float, engaged_sessions: int, key_events: float}>
     */
    public function channels(Website $website, CarbonInterface $from, CarbonInterface $until): Collection
    {
        $rows = $this->days($website, $from, $until)
            ->selectRaw('channel_group, SUM(sessions) as sessions, SUM(engaged_sessions) as engaged_sessions, SUM(key_events) as key_events')
            ->groupBy('channel_group')
            ->toBase()
            ->get();
        $total = (int) $rows->sum('sessions');

        return $rows
            ->map(fn (object $row): array => [
                'channel_group' => (string) $row->channel_group,
                'sessions' => (int) $row->sessions,
                'share' => $total === 0 ? null : round((int) $row->sessions / $total * 100, 1),
                'engaged_sessions' => (int) $row->engaged_sessions,
                'key_events' => round((float) $row->key_events, 2),
            ])
            ->sortBy([['sessions', 'desc'], ['channel_group', 'asc']])
            ->values();
    }

    /**
     * The sources and media with the most sessions.
     *
     * @return Collection<int, array{source: string, medium: string, sessions: int, engaged_sessions: int, key_events: float}>
     */
    public function sources(Website $website, CarbonInterface $from, CarbonInterface $until, int $limit = 15): Collection
    {
        return $this->days($website, $from, $until)
            ->selectRaw('source, medium, SUM(sessions) as sessions, SUM(engaged_sessions) as engaged_sessions, SUM(key_events) as key_events')
            ->groupBy('source', 'medium')
            ->orderByDesc('sessions')
            ->orderBy('source')
            ->orderBy('medium')
            ->limit($limit)
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'source' => (string) $row->source,
                'medium' => (string) $row->medium,
                'sessions' => (int) $row->sessions,
                'engaged_sessions' => (int) $row->engaged_sessions,
                'key_events' => round((float) $row->key_events, 2),
            ]);
    }

    /**
     * @return Builder<GoogleAnalyticsDay>
     */
    private function days(Website $website, CarbonInterface $from, CarbonInterface $until): Builder
    {
        return $website->googleAnalyticsDays()->getQuery()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $until->toDateString());
    }
}
