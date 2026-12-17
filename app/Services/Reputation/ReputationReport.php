<?php

namespace App\Services\Reputation;

use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Models\ReputationItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Reviews and mentions at a glance, for the clients the member sees:
 * average rating, what still needs a response (and is overdue), negative
 * items, and how many of those needing a response got one, and how fast.
 */
class ReputationReport
{
    /**
     * Items published since a time, or between two (both inclusive, UTC)
     * when the end is given; open and overdue items are those of now.
     *
     * @return array{reviews: int, average_rating: ?float, open: int, overdue: int, negative: int, needed_response: int, responded: int, response_rate: ?float, median_response_hours: ?float}
     */
    public function summary(CarbonImmutable $since, ?int $workspaceId = null, ?CarbonImmutable $until = null): array
    {
        $scoped = fn (): Builder => ReputationItem::query()->when($workspaceId, fn (Builder $query) => $query->where('workspace_id', $workspaceId));
        $recent = fn (): Builder => $scoped()->where('published_at', '>=', $since)->when($until !== null, fn (Builder $query) => $query->where('published_at', '<=', $until));
        $rated = $recent()->whereNotNull('rating')->toBase()->selectRaw('COUNT(*) as reviews, AVG(rating) as average')->first();
        $needed = $recent()->where('status', '!=', ReputationStatus::NotNeeded)->count();
        $respondedHours = $recent()
            ->where('status', ReputationStatus::Responded)
            ->get(['created_at', 'published_at', 'responded_at'])
            ->map(fn (ReputationItem $item): float => max(0, CarbonImmutable::parse($item->created_at)->max($item->published_at)->diffInMinutes($item->responded_at)) / 60)
            ->sort()
            ->values();

        return [
            'reviews' => (int) ($rated->reviews ?? 0),
            'average_rating' => $rated?->average === null ? null : round((float) $rated->average, 1),
            'open' => $scoped()->whereIn('status', ReputationStatus::open())->count(),
            'overdue' => $scoped()->overdue()->count(),
            'negative' => $recent()->where('sentiment', Sentiment::Negative)->count(),
            'needed_response' => $needed,
            'responded' => $respondedHours->count(),
            'response_rate' => $needed > 0 ? round($respondedHours->count() / $needed * 100, 1) : null,
            'median_response_hours' => $respondedHours->isEmpty() ? null : round((float) $respondedHours->median(), 1),
        ];
    }
}
