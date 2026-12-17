<?php

namespace App\Services\Reputation;

use App\Enums\ListeningTermKind;
use App\Models\ListeningTerm;
use App\Models\ReputationItem;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * The hashtags, handles and words tracked for each client, its own and its
 * competitors'. Reviews and mentions are matched to the active terms they
 * contain as they are recorded; a term added later is matched to what is
 * already recorded. A mention naming only competitors' terms is about
 * those competitors.
 */
class Listening
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Track a term for a client, a competitor's when one is named, and
     * match it to the client's reviews and mentions already recorded.
     *
     * @return array{term: ListeningTerm, matched: int}
     */
    public function track(int $workspaceId, string $term, ?string $competitor, User $actor): array
    {
        $term = trim((string) preg_replace('/\s+/u', ' ', $term));
        $kind = ListeningTermKind::of($term);
        $competitor = trim((string) preg_replace('/\s+/u', ' ', (string) $competitor));

        if (! $kind->isWellFormed($term)) {
            throw ValidationException::withMessages(['term' => match ($kind) {
                ListeningTermKind::Hashtag => 'A hashtag is # followed by letters, numbers or underscores, without spaces.',
                ListeningTermKind::Handle => 'A handle is @ followed by letters, numbers, underscores or dots, without spaces.',
                ListeningTermKind::Keyword => 'Enter a name or words of up to 100 characters.',
            }]);
        }

        if (mb_strlen($competitor) > 150) {
            throw ValidationException::withMessages(['competitor' => 'Enter the competitor\'s name in up to 150 characters.']);
        }

        $normalized = mb_strtolower($term);

        if (ListeningTerm::query()->where('workspace_id', $workspaceId)->where('normalized', $normalized)->exists()) {
            throw ValidationException::withMessages(['term' => 'This client already tracks this term.']);
        }

        $this->ensureRoomFor($workspaceId);

        try {
            $listeningTerm = ListeningTerm::query()->create([
                'workspace_id' => $workspaceId,
                'kind' => $kind,
                'term' => $term,
                'normalized' => $normalized,
                'competitor' => $competitor === '' ? null : $competitor,
                'is_active' => true,
                'created_by_user_id' => $actor->getKey(),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['term' => 'This client already tracks this term.']);
        }

        $matched = $this->matchRecorded($listeningTerm);
        $this->audit->log('listening.term_added', "Tracking {$term}".($listeningTerm->isCompetitors() ? " for {$listeningTerm->competitor}" : ''), $listeningTerm, ['matched' => $matched], $actor);

        return ['term' => $listeningTerm, 'matched' => $matched];
    }

    /**
     * Stop matching the term to new mentions and asking the listening
     * provider for it. Its matches stay.
     */
    public function pause(ListeningTerm $term, User $actor): ListeningTerm
    {
        if (! $term->is_active) {
            throw ValidationException::withMessages(['term' => 'This term is already paused.']);
        }

        $term->forceFill(['is_active' => false])->save();
        $this->audit->log('listening.term_paused', "Paused {$term->term}", $term, [], $actor);

        return $term;
    }

    /**
     * Track a paused term again, matching it to what was recorded while it
     * was paused.
     *
     * @return array{term: ListeningTerm, matched: int}
     */
    public function resume(ListeningTerm $term, User $actor): array
    {
        if ($term->is_active) {
            throw ValidationException::withMessages(['term' => 'This term is already tracked.']);
        }

        $this->ensureRoomFor($term->workspace_id);
        $term->forceFill(['is_active' => true])->save();
        $matched = $this->matchRecorded($term);
        $this->audit->log('listening.term_resumed', "Tracking {$term->term} again", $term, ['matched' => $matched], $actor);

        return ['term' => $term, 'matched' => $matched];
    }

    private function ensureRoomFor(int $workspaceId): void
    {
        $limit = (int) config('fynnhub.listening.max_terms_per_client');

        if (ListeningTerm::query()->where('workspace_id', $workspaceId)->where('is_active', true)->count() >= $limit) {
            throw ValidationException::withMessages(['term' => "A client tracks up to {$limit} active terms. Pause or remove one first."]);
        }
    }

    /**
     * The client's active terms that the text contains.
     *
     * @return Collection<int, ListeningTerm>
     */
    public function matching(int $workspaceId, string $text): Collection
    {
        return ListeningTerm::query()
            ->where('workspace_id', $workspaceId)
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->filter(fn (ListeningTerm $term): bool => preg_match($term->pattern(), $text) === 1)
            ->values();
    }

    /**
     * The competitors a mention is about when every term it contains is a
     * competitor's; null when it contains none or any of the client's own.
     *
     * @param  Collection<int, ListeningTerm>  $terms
     */
    public static function competitorOf(Collection $terms): ?string
    {
        if ($terms->isEmpty() || ! $terms->every(fn (ListeningTerm $term): bool => $term->isCompetitors())) {
            return null;
        }

        return mb_substr($terms->pluck('competitor')->unique()->sort()->implode(', '), 0, 150);
    }

    /**
     * @param  Collection<int, ListeningTerm>  $terms
     */
    public function attach(ReputationItem $item, Collection $terms): void
    {
        if ($terms->isNotEmpty()) {
            $item->terms()->attach($terms->mapWithKeys(fn (ListeningTerm $term): array => [$term->getKey() => ['organization_id' => $item->organization_id]])->all());
        }
    }

    /**
     * Match a term to the client's reviews and mentions already recorded
     * and not matched to it yet. Only the match is added: whether an item
     * needs a response was decided when it arrived.
     */
    private function matchRecorded(ListeningTerm $term): int
    {
        $matched = 0;

        ReputationItem::query()
            ->where('workspace_id', $term->workspace_id)
            ->whereDoesntHave('terms', fn (Builder $query) => $query->whereKey($term->getKey()))
            ->select(['id', 'organization_id', 'title', 'body'])
            ->chunkById(500, function (Collection $items) use ($term, &$matched): void {
                $ids = $items
                    ->filter(fn (ReputationItem $item): bool => preg_match($term->pattern(), trim($item->title.' '.$item->body)) === 1)
                    ->mapWithKeys(fn (ReputationItem $item): array => [$item->getKey() => ['organization_id' => $item->organization_id]])
                    ->all();

                if ($ids !== []) {
                    $term->items()->attach($ids);
                    $matched += count($ids);
                }
            });

        return $matched;
    }
}
