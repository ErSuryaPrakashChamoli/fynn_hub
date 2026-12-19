<?php

namespace App\Services\Social;

use App\Enums\InsightSource;
use App\Enums\PublicationStatus;
use App\Models\Publication;
use App\Models\PublicationInsight;
use App\Models\SocialAccount;
use App\Models\SocialAccountInsight;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Figures of published posts and social accounts, each kept as of a day
 * with its source: read from the platform by the daily sync, or entered
 * by a member from the platform's insights where no sync exists (posts by
 * hand, platforms without an API). The newest figures of a post or an
 * account are the ones shown and reported, with their source and day.
 */
class SocialInsights
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Keep figures a member read from the platform's insights for a post.
     * Entering figures again for the same day corrects them.
     *
     * @param  array<string, mixed>  $data  as_of, reach, views, likes, comments, shares, saves, clicks, note
     */
    public function recordPost(Publication $publication, array $data, User $actor): PublicationInsight
    {
        if ($publication->status !== PublicationStatus::Published || $publication->published_at === null) {
            throw ValidationException::withMessages(['as_of' => 'Figures are kept for published posts only.']);
        }

        $asOf = $this->day($data['as_of'] ?? null);

        if ($asOf->toDateString() < CarbonImmutable::instance($publication->published_at)->setTimezone(TenantContext::timezone())->toDateString()) {
            throw ValidationException::withMessages(['as_of' => 'The figures cannot be from before the post went out.']);
        }

        $figures = [];

        foreach (PublicationInsight::Figures as $figure) {
            $figures[$figure] = $this->count($data[$figure] ?? null, $figure);
        }

        if (array_filter($figures, fn (?int $value): bool => $value !== null) === []) {
            throw ValidationException::withMessages(['reach' => 'Enter at least one figure.']);
        }

        $insight = $this->ofDay(PublicationInsight::query(), ['publication_id' => $publication->getKey(), 'source' => InsightSource::Entered], $asOf->toDateString(), [
            ...$figures,
            'workspace_id' => $publication->workspace_id,
            'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 500) : null,
            'recorded_by_user_id' => $actor->getKey(),
        ]);

        $this->audit->log('publication.insights_recorded', "Figures of a post on {$publication->socialAccount->name} entered as of {$asOf->toDateString()}", $publication, ['insight' => $insight->getKey()], $actor);

        return $insight;
    }

    /**
     * Keep a follower count a member read from the platform for an account.
     *
     * @param  array<string, mixed>  $data  as_of, followers, note
     */
    public function recordAccount(SocialAccount $account, array $data, User $actor): SocialAccountInsight
    {
        $asOf = $this->day($data['as_of'] ?? null);
        $followers = $this->count($data['followers'] ?? null, 'followers');

        if ($followers === null) {
            throw ValidationException::withMessages(['followers' => 'Enter the number of followers.']);
        }

        $insight = $this->ofDay(SocialAccountInsight::query(), ['social_account_id' => $account->getKey(), 'source' => InsightSource::Entered], $asOf->toDateString(), [
            'workspace_id' => $account->workspace_id,
            'followers' => $followers,
            'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 500) : null,
            'recorded_by_user_id' => $actor->getKey(),
        ]);

        $this->audit->log('social_account.followers_recorded', "Followers of {$account->name} entered as of {$asOf->toDateString()}", $account, ['followers' => $followers], $actor);

        return $insight;
    }

    /**
     * Keep figures the sync read from the platform today; a second read on
     * the same day replaces the first.
     *
     * @param  array<string, int>  $figures
     */
    public function storeSynced(Publication $publication, array $figures): PublicationInsight
    {
        $values = [];

        foreach (PublicationInsight::Figures as $figure) {
            $values[$figure] = isset($figures[$figure]) ? max(0, (int) $figures[$figure]) : null;
        }

        return $this->ofDay(
            PublicationInsight::query(),
            ['publication_id' => $publication->getKey(), 'source' => InsightSource::Synced],
            CarbonImmutable::today(TenantContext::timezone())->toDateString(),
            [...$values, 'workspace_id' => $publication->workspace_id],
        );
    }

    public function storeSyncedFollowers(SocialAccount $account, int $followers): SocialAccountInsight
    {
        return $this->ofDay(
            SocialAccountInsight::query(),
            ['social_account_id' => $account->getKey(), 'source' => InsightSource::Synced],
            CarbonImmutable::today(TenantContext::timezone())->toDateString(),
            ['workspace_id' => $account->workspace_id, 'followers' => max(0, $followers)],
        );
    }

    /**
     * An account over a period: followers at its end and change since its
     * start, posts published in it with the newest figures of each (up to
     * the end of the period), and the best posts by engagement.
     *
     * @return array{followers: ?int, followers_change: ?int, followers_as_of: ?CarbonImmutable, followers_source: ?InsightSource, posts: int, measured: int, reach: ?int, views: ?int, engagements: ?int, average_engagement: ?float, as_of: ?CarbonImmutable, sources: list<InsightSource>, top: list<array{publication: Publication, engagements: ?int, reach: ?int, as_of: CarbonImmutable, source: InsightSource}>}
     */
    public function accountSummary(SocialAccount $account, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $timezone = TenantContext::timezone();
        $end = $this->followersAsOf(SocialAccountInsight::query()->where('social_account_id', $account->getKey()), $until->setTimezone($timezone)->toDateString())->first();
        $start = $this->followersAsOf(SocialAccountInsight::query()->where('social_account_id', $account->getKey()), $from->setTimezone($timezone)->subDay()->toDateString())->first();
        $posts = $this->postFigures(Publication::query()->where('social_account_id', $account->getKey()), $from, $until);

        $top = $posts
            ->filter(fn (array $post): bool => $post['insight'] !== null && $post['insight']->engagements() !== null)
            ->sortByDesc(fn (array $post): int => (int) $post['insight']->engagements())
            ->take(5)
            ->map(fn (array $post): array => [
                'publication' => $post['publication'],
                'engagements' => $post['insight']->engagements(),
                'reach' => $post['insight']->reach,
                'as_of' => CarbonImmutable::instance($post['insight']->as_of),
                'source' => $post['insight']->source,
            ])
            ->values()
            ->all();

        return [
            'followers' => $end?->followers,
            'followers_change' => $end !== null && $start !== null ? $end->followers - $start->followers : null,
            'followers_as_of' => $end === null ? null : CarbonImmutable::instance($end->as_of),
            'followers_source' => $end?->source,
            ...$this->totals($posts),
            'top' => $top,
        ];
    }

    /**
     * The posts an account published in a period, oldest first, each with
     * its newest figures up to the end of the period.
     *
     * @return Collection<int, array{publication: Publication, insight: ?PublicationInsight}>
     */
    public function posts(SocialAccount $account, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        return $this->postFigures(Publication::query()->where('social_account_id', $account->getKey())->with('contentItem'), $from, $until);
    }

    /**
     * A client's social figures for a period: posts published in it with
     * the newest figures of each up to the end of the period, and the
     * followers of its accounts at that end.
     *
     * @return array{posts: int, measured: int, reach: ?int, views: ?int, engagements: ?int, average_engagement: ?float, followers: ?int, as_of: ?CarbonImmutable, sources: list<InsightSource>}
     */
    public function workspaceSummary(int $workspaceId, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $posts = $this->postFigures(Publication::query()->where('workspace_id', $workspaceId), $from, $until);
        $totals = $this->totals($posts);
        $followers = null;
        $day = $until->setTimezone(TenantContext::timezone())->toDateString();

        foreach (SocialAccount::query()->where('workspace_id', $workspaceId)->orderBy('id')->pluck('id') as $accountId) {
            $latest = $this->followersAsOf(SocialAccountInsight::query()->where('social_account_id', $accountId), $day)->first();

            if ($latest !== null) {
                $followers = ($followers ?? 0) + $latest->followers;
                $totals['as_of'] = $totals['as_of'] === null || $latest->as_of->gt($totals['as_of']) ? CarbonImmutable::instance($latest->as_of) : $totals['as_of'];

                if (! in_array($latest->source, $totals['sources'], true)) {
                    $totals['sources'][] = $latest->source;
                }
            }
        }

        return [...$totals, 'followers' => $followers];
    }

    /**
     * Posts published between the two moments, each with its newest
     * figures dated no later than the last day.
     *
     * @param  Builder<Publication>  $query
     * @return Collection<int, array{publication: Publication, insight: ?PublicationInsight}>
     */
    private function postFigures(Builder $query, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        $posts = $query->where('status', PublicationStatus::Published)->whereBetween('published_at', [$from->utc(), $until->utc()])->with('socialAccount')->orderBy('published_at')->get();
        $insights = PublicationInsight::query()
            ->whereIn('publication_id', $posts->modelKeys())
            ->whereDate('as_of', '<=', $until->setTimezone(TenantContext::timezone())->toDateString())
            ->orderBy('as_of')
            ->orderBy('id')
            ->get()
            ->keyBy('publication_id');

        return $posts->map(fn (Publication $publication): array => ['publication' => $publication, 'insight' => $insights->get($publication->getKey())]);
    }

    /**
     * @param  Collection<int, array{publication: Publication, insight: ?PublicationInsight}>  $posts
     * @return array{posts: int, measured: int, reach: ?int, views: ?int, engagements: ?int, average_engagement: ?float, as_of: ?CarbonImmutable, sources: list<InsightSource>}
     */
    private function totals(Collection $posts): array
    {
        $insights = $posts->pluck('insight')->filter()->values();
        $sum = function (callable $figure) use ($insights): ?int {
            $known = $insights->map($figure)->filter(fn (?int $value): bool => $value !== null);

            return $known->isEmpty() ? null : (int) $known->sum();
        };
        $engaged = $insights->map(fn (PublicationInsight $insight): ?int => $insight->engagements())->filter(fn (?int $value): bool => $value !== null);
        $latest = $insights->max(fn (PublicationInsight $insight): string => $insight->as_of->toDateString());

        return [
            'posts' => $posts->count(),
            'measured' => $insights->count(),
            'reach' => $sum(fn (PublicationInsight $insight): ?int => $insight->reach),
            'views' => $sum(fn (PublicationInsight $insight): ?int => $insight->views),
            'engagements' => $engaged->isEmpty() ? null : (int) $engaged->sum(),
            'average_engagement' => $engaged->isEmpty() ? null : round($engaged->sum() / $engaged->count(), 1),
            'as_of' => $latest === null ? null : CarbonImmutable::parse($latest),
            'sources' => $insights->map(fn (PublicationInsight $insight): InsightSource => $insight->source)->unique(fn (InsightSource $source): string => $source->value)->values()->all(),
        ];
    }

    /**
     * The figures of one day and source, updated, or new when there are
     * none yet.
     *
     * @template TModel of PublicationInsight|SocialAccountInsight
     *
     * @param  Builder<TModel>  $query
     * @param  array<string, mixed>  $keys
     * @param  array<string, mixed>  $values
     * @return TModel
     */
    private function ofDay(Builder $query, array $keys, string $day, array $values): PublicationInsight|SocialAccountInsight
    {
        $existing = (clone $query)->where($keys)->whereDate('as_of', $day)->first();

        if ($existing !== null) {
            $existing->update($values);

            return $existing;
        }

        return $query->create([...$keys, 'as_of' => $day, ...$values]);
    }

    /**
     * @param  Builder<SocialAccountInsight>  $query
     * @return Builder<SocialAccountInsight>
     */
    private function followersAsOf(Builder $query, string $day): Builder
    {
        return $query->whereDate('as_of', '<=', $day)->orderByDesc('as_of')->orderByDesc('id');
    }

    private function day(mixed $value): CarbonImmutable
    {
        if (blank($value)) {
            throw ValidationException::withMessages(['as_of' => 'Enter the day the figures are from.']);
        }

        try {
            $day = CarbonImmutable::parse($value instanceof DateTimeInterface ? $value->format('Y-m-d') : (string) $value, TenantContext::timezone())->startOfDay();
        } catch (InvalidFormatException) {
            throw ValidationException::withMessages(['as_of' => 'Enter a valid date.']);
        }

        if ($day->toDateString() > CarbonImmutable::today(TenantContext::timezone())->toDateString()) {
            throw ValidationException::withMessages(['as_of' => 'The figures cannot be from the future.']);
        }

        return $day;
    }

    private function count(mixed $value, string $field): ?int
    {
        if (blank($value)) {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
            throw ValidationException::withMessages([$field => 'Enter a whole number, zero or more.']);
        }

        return (int) $value;
    }
}
