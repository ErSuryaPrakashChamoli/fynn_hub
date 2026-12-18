<?php

namespace App\Services\Reputation;

use App\Enums\Permission;
use App\Enums\ReplyTarget;
use App\Enums\ReputationKind;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Enums\WorkflowTrigger;
use App\Models\Membership;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Services\Ai\AiAssistant;
use App\Services\Ai\AiDraftFailed;
use App\Services\Audit\AuditLogger;
use App\Services\Marketing\Workflows\WorkflowSubjects;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reviews and mentions and the response to them. Sentiment comes from the
 * star rating, or is estimated from the words, until a member sets it. A
 * response is due within the configured hours (sooner for negative ones);
 * positive and neutral mentions need none. Replies are drafted, approved by
 * a member who may approve content, then posted on the platform by hand
 * and recorded here. Items are matched to the client's tracked terms as
 * they arrive; a mention naming only competitors' terms needs no response.
 */
class Reputation
{
    public function __construct(private SentimentEstimator $estimator, private AuditLogger $audit, private AiAssistant $ai, private WorkflowSubjects $workflows, private Listening $listening) {}

    /**
     * Record a review or mention. Returns null when the same item was
     * already recorded from this source (same ID, or the same author, day
     * and text). `channel` is where a listening tool found a mention, or
     * what kind of post or comment a platform's item is; `reply_target`
     * marks a comment whose reply FLI can post.
     *
     * @param  array{kind?: ReputationKind|string|null, external_id?: ?string, author_name?: ?string, rating?: mixed, title?: ?string, body?: ?string, url?: ?string, channel?: ?string, reply_target?: ?ReplyTarget, published_at?: mixed}  $data
     */
    public function record(ReputationSource $source, array $data, ?User $actor = null): ?ReputationItem
    {
        if (! $source->is_active) {
            throw ValidationException::withMessages(['reputation_source_id' => 'This source is switched off.']);
        }

        $body = trim((string) ($data['body'] ?? ''));

        if ($body === '' && blank($data['rating'] ?? null)) {
            throw ValidationException::withMessages(['body' => 'Enter the text of the review or mention.']);
        }

        $rating = $this->rating($data['rating'] ?? null);
        $publishedAt = $this->publishedAt($data['published_at'] ?? null);
        $kind = match (true) {
            ($data['kind'] ?? null) instanceof ReputationKind => $data['kind'],
            filled($data['kind'] ?? null) => ReputationKind::from((string) $data['kind']),
            default => $source->platform->defaultKind(),
        };
        $url = filled($data['url'] ?? null) ? trim((string) $data['url']) : null;

        if ($url !== null && (! preg_match('#^https?://\S+$#i', $url) || mb_strlen($url) > 500)) {
            throw ValidationException::withMessages(['url' => 'Enter the link as a full web address.']);
        }

        [$sentiment, $sentimentSource] = $rating !== null
            ? [SentimentEstimator::fromRating($rating), ReputationItem::SentimentFromRating]
            : [$this->estimator->estimate(trim(($data['title'] ?? '').' '.$body))['sentiment'], ReputationItem::SentimentFromWords];
        $externalId = filled($data['external_id'] ?? null) ? mb_substr(trim((string) $data['external_id']), 0, 191) : null;
        $author = filled($data['author_name'] ?? null) ? mb_substr(trim((string) $data['author_name']), 0, 150) : null;
        $title = filled($data['title'] ?? null) ? mb_substr(trim((string) $data['title']), 0, 200) : null;
        $terms = $this->listening->matching($source->workspace_id, trim($title.' '.$body));
        $competitor = $kind === ReputationKind::Mention ? Listening::competitorOf($terms) : null;
        $fingerprint = $externalId !== null
            ? self::fingerprintOfId($externalId)
            : hash('sha256', 'text|'.mb_strtolower((string) $author).'|'.$publishedAt->toDateString().'|'.mb_strtolower((string) preg_replace('/\s+/', ' ', $body)));

        if ($source->items()->where('fingerprint', $fingerprint)->exists()) {
            return null;
        }

        try {
            $item = DB::transaction(fn (): ReputationItem => tap($source->items()->create([
                'organization_id' => $source->organization_id,
                'workspace_id' => $source->workspace_id,
                'kind' => $kind,
                'external_id' => $externalId,
                'fingerprint' => $fingerprint,
                'author_name' => $author,
                'rating' => $rating,
                'title' => $title,
                'body' => $body,
                'url' => $url,
                'channel' => filled($data['channel'] ?? null) ? mb_substr(trim((string) $data['channel']), 0, 100) : null,
                'reply_target' => $data['reply_target'] ?? null,
                'competitor' => $competitor,
                'published_at' => $publishedAt,
                'sentiment' => $sentiment,
                'sentiment_source' => $sentimentSource,
                ...$this->responseNeeded($kind, $sentiment, competitor: $competitor),
                'created_by_user_id' => $actor?->getKey(),
            ]), fn (ReputationItem $item) => $this->listening->attach($item, $terms)));
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        $this->audit->log('reputation.recorded', "Recorded a {$sentiment->value} {$kind->value} from {$source->name}".($competitor === null ? '' : " about {$competitor}"), $item, ['rating' => $rating], $actor);

        if ($kind === ReputationKind::Review) {
            $this->workflows->fire($item, WorkflowTrigger::ReviewReceived, $sentiment->value);
        }

        return $item;
    }

    /**
     * A member's own reading of the sentiment. Moving to or from negative
     * changes how soon an open item must be answered.
     */
    public function setSentiment(ReputationItem $item, Sentiment $sentiment, User $actor): ReputationItem
    {
        $changes = ['sentiment' => $sentiment, 'sentiment_source' => ReputationItem::SentimentFromMember, ...$this->dueChanges($item, $sentiment)];
        $from = $item->sentiment;
        $item->forceFill($changes)->save();
        $this->audit->log('reputation.sentiment_set', "Sentiment set to {$sentiment->value}", $item, ['from' => $from->value, 'to' => $sentiment->value], $actor);

        return $item;
    }

    /**
     * A review changed on its platform: its rating and text are replaced
     * and, unless a member set it, its sentiment follows them (and with it
     * when an open item must be answered). Returns whether anything
     * changed.
     */
    public function revise(ReputationItem $item, ?int $rating, string $body): bool
    {
        $body = trim($body);

        if ($item->rating === $rating && (string) $item->body === $body) {
            return false;
        }

        $changes = ['rating' => $rating, 'body' => $body];

        if ($item->sentiment_source !== ReputationItem::SentimentFromMember) {
            [$sentiment, $source] = $rating !== null
                ? [SentimentEstimator::fromRating($rating), ReputationItem::SentimentFromRating]
                : [$this->estimator->estimate(trim($item->title.' '.$body))['sentiment'], ReputationItem::SentimentFromWords];
            $changes += ['sentiment' => $sentiment, 'sentiment_source' => $source];

            if ($sentiment !== $item->sentiment) {
                $changes += $this->dueChanges($item, $sentiment);
            }
        }

        $from = $item->rating;
        $item->forceFill($changes)->save();
        $this->audit->log('reputation.revised', 'Changed on the platform', $item, ['rating_from' => $from, 'rating_to' => $rating]);

        return true;
    }

    /**
     * A reply found on the platform, posted there rather than through FLI:
     * an item still waiting for a response counts as answered. Returns
     * whether it did.
     */
    public function respondedOnPlatform(ReputationItem $item, string $reply, CarbonImmutable $respondedAt): bool
    {
        if (! $item->status->isOpen()) {
            return false;
        }

        $item->forceFill([
            'reply' => mb_substr(trim($reply), 0, 5000),
            'responded_at' => $respondedAt->min(CarbonImmutable::now()),
            'responded_by_user_id' => null,
            'status' => ReputationStatus::Responded,
        ])->save();
        $this->audit->log('reputation.responded', 'Reply found on the platform', $item);

        return true;
    }

    /**
     * The fingerprint of an item recorded with the platform's own ID.
     */
    public static function fingerprintOfId(string $externalId): string
    {
        return hash('sha256', 'id|'.mb_substr(trim($externalId), 0, 191));
    }

    /**
     * Give the item to a member of the organisation who may manage
     * marketing and sees its client, or to no one.
     */
    public function assign(ReputationItem $item, ?User $assignee, User $actor): ReputationItem
    {
        if ($assignee !== null && ! self::assignableMembers($item->workspace_id)->contains(fn (User $member): bool => $member->is($assignee))) {
            throw ValidationException::withMessages(['assigned_user_id' => 'Choose a member who manages marketing for this client.']);
        }

        $item->forceFill(['assigned_user_id' => $assignee?->getKey()])->save();
        $this->audit->log('reputation.assigned', $assignee === null ? 'Unassigned' : "Assigned to {$assignee->name}", $item, [], $actor);

        return $item;
    }

    /**
     * Draft (or redraft) the reply. A redraft needs approving again.
     */
    public function draftReply(ReputationItem $item, string $reply, User $actor, bool $suggestedByAi = false): ReputationItem
    {
        $reply = trim($reply);

        $this->ensureOpen($item);

        if ($reply === '') {
            throw ValidationException::withMessages(['reply_draft' => 'Write the reply.']);
        }

        $item->forceFill([
            'reply_draft' => mb_substr($reply, 0, 5000),
            'reply_draft_by_ai' => $suggestedByAi,
            'drafted_by_user_id' => $actor->getKey(),
            'approved_by_user_id' => null,
            'approved_at' => null,
            'status' => ReputationStatus::Drafted,
        ])->save();
        $this->audit->log('reputation.reply_drafted', $suggestedByAi ? 'Reply suggested by AI' : 'Reply drafted', $item, $suggestedByAi ? ['ai' => true] : [], $actor);

        return $item;
    }

    /**
     * A reply suggested by the AI, saved as the draft for a member to edit
     * and for a member who approves content to approve, like any other.
     * Only the business's name, the platform, the rating, the customer's
     * words and the member's guidance are sent.
     */
    public function suggestReply(ReputationItem $item, User $actor, ?string $guidance = null): ReputationItem
    {
        $this->ensureOpen($item);

        try {
            $reply = $this->ai->draft('reputation.reply', ReplyPrompt::for($item, mb_substr(trim((string) $guidance), 0, 500)), $item, $actor);
        } catch (AiDraftFailed $failure) {
            throw ValidationException::withMessages(['reply_draft' => $failure->getMessage()]);
        }

        return $this->draftReply($item, self::unquote($reply), $actor, suggestedByAi: true);
    }

    private function ensureOpen(ReputationItem $item): void
    {
        if (! $item->status->isOpen()) {
            throw ValidationException::withMessages(['reply_draft' => 'This item is closed. Reopen it to reply.']);
        }
    }

    /**
     * The reply without quotation marks wrapped around the whole of it.
     */
    private static function unquote(string $reply): string
    {
        $reply = trim($reply);

        return preg_match('/^(["\x{201C}])(.*)(["\x{201D}])$/us', $reply, $matches) === 1 && ! str_contains($matches[2], '"') ? trim($matches[2]) : $reply;
    }

    public function approveReply(ReputationItem $item, User $actor): ReputationItem
    {
        if (! $actor->hasPermission(Permission::ApproveContent)) {
            throw ValidationException::withMessages(['reply_draft' => 'Only members who approve content can approve replies.']);
        }

        if ($item->status !== ReputationStatus::Drafted) {
            throw ValidationException::withMessages(['reply_draft' => 'Only a drafted reply can be approved.']);
        }

        $item->forceFill(['status' => ReputationStatus::Approved, 'approved_by_user_id' => $actor->getKey(), 'approved_at' => now()])->save();
        $this->audit->log('reputation.reply_approved', 'Reply approved', $item, [], $actor);

        return $item;
    }

    /**
     * Record that the approved reply was posted on the platform, as posted
     * (edits made while posting are kept), and when.
     */
    public function markResponded(ReputationItem $item, ?string $postedReply, mixed $respondedAt, User $actor): ReputationItem
    {
        if ($item->status !== ReputationStatus::Approved) {
            throw ValidationException::withMessages(['reply' => 'Approve the reply before recording it as posted.']);
        }

        $time = CarbonImmutable::parse((string) $respondedAt, TenantContext::timezone())->setTimezone((string) config('app.timezone'));

        if ($time->isFuture()) {
            throw ValidationException::withMessages(['responded_at' => 'The reply cannot have been posted in the future.']);
        }

        if ($time->lessThan(CarbonImmutable::parse($item->published_at)->startOfDay())) {
            throw ValidationException::withMessages(['responded_at' => 'The reply cannot come before the review.']);
        }

        $item->forceFill([
            'reply' => filled($postedReply) ? mb_substr(trim((string) $postedReply), 0, 5000) : $item->reply_draft,
            'responded_at' => $time,
            'responded_by_user_id' => $actor->getKey(),
            'status' => ReputationStatus::Responded,
        ])->save();
        $this->audit->log('reputation.responded', 'Reply posted', $item, [], $actor);

        return $item;
    }

    public function close(ReputationItem $item, string $reason, User $actor): ReputationItem
    {
        $reason = trim($reason);

        if (! $item->status->isOpen()) {
            throw ValidationException::withMessages(['closed_reason' => 'This item is already closed.']);
        }

        if ($reason === '') {
            throw ValidationException::withMessages(['closed_reason' => 'Say why no response is needed.']);
        }

        $item->forceFill(['status' => ReputationStatus::NotNeeded, 'closed_reason' => mb_substr($reason, 0, 500), 'response_due_at' => null])->save();
        $this->audit->log('reputation.closed', 'No response needed: '.$reason, $item, [], $actor);

        return $item;
    }

    /**
     * Open an item closed as needing no response again, due from now.
     */
    public function reopen(ReputationItem $item, User $actor): ReputationItem
    {
        if ($item->status !== ReputationStatus::NotNeeded) {
            throw ValidationException::withMessages(['status' => 'Only items closed without a response can be reopened.']);
        }

        $item->forceFill(['status' => ReputationStatus::New, 'closed_reason' => null, 'response_due_at' => $this->dueAt($item->sentiment, CarbonImmutable::now())])->save();
        $this->audit->log('reputation.reopened', 'Reopened', $item, [], $actor);

        return $item;
    }

    /**
     * Status and due time for a new item: mentions of a competitor, and
     * mentions that are not negative, need no response.
     *
     * @return array{status: ReputationStatus, response_due_at: ?CarbonImmutable, closed_reason: ?string}
     */
    private function responseNeeded(ReputationKind $kind, Sentiment $sentiment, ?CarbonImmutable $from = null, ?string $competitor = null): array
    {
        if ($competitor !== null) {
            return ['status' => ReputationStatus::NotNeeded, 'response_due_at' => null, 'closed_reason' => mb_substr("A mention of a competitor ({$competitor}).", 0, 500)];
        }

        if ($kind === ReputationKind::Mention && $sentiment !== Sentiment::Negative) {
            return ['status' => ReputationStatus::NotNeeded, 'response_due_at' => null, 'closed_reason' => 'A mention that is not negative.'];
        }

        return ['status' => ReputationStatus::New, 'response_due_at' => $this->dueAt($sentiment, $from ?? CarbonImmutable::now()), 'closed_reason' => null];
    }

    /**
     * How an item's response changes with a new sentiment: a new item may
     * stop needing one (a mention no longer negative), and an open one is
     * due sooner or later.
     *
     * @return array<string, mixed>
     */
    private function dueChanges(ReputationItem $item, Sentiment $sentiment): array
    {
        return match (true) {
            $item->status === ReputationStatus::New => $this->responseNeeded($item->kind, $sentiment, CarbonImmutable::parse($item->created_at)),
            $item->status->isOpen() => ['response_due_at' => $this->dueAt($sentiment, CarbonImmutable::parse($item->created_at))],
            default => [],
        };
    }

    private function dueAt(Sentiment $sentiment, CarbonImmutable $from): CarbonImmutable
    {
        return $from->addHours((int) config('fynnhub.reputation.response_hours.'.$sentiment->value, 72));
    }

    private function rating(mixed $value): ?int
    {
        if (blank($value)) {
            return null;
        }

        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1 || (int) $value > 5) {
            throw ValidationException::withMessages(['rating' => 'A rating is a whole number of stars from 1 to 5.']);
        }

        return (int) $value;
    }

    private function publishedAt(mixed $value): CarbonImmutable
    {
        if (blank($value)) {
            return CarbonImmutable::now();
        }

        $time = CarbonImmutable::parse((string) $value, TenantContext::timezone())->setTimezone((string) config('app.timezone'));

        if ($time->isFuture()) {
            throw ValidationException::withMessages(['published_at' => 'The review cannot be from the future.']);
        }

        return $time;
    }

    /**
     * Active members who manage marketing and see the client, by name.
     *
     * @return Collection<int, User>
     */
    public static function assignableMembers(int $workspaceId): Collection
    {
        return Membership::query()
            ->where('organization_id', TenantContext::id())
            ->where('is_active', true)
            ->with(['user', 'workspaces', 'customRole'])
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->user?->is_active !== false
                && $membership->grants(Permission::ManageMarketing)
                && ($membership->visibleWorkspaceIds() === null || in_array($workspaceId, $membership->visibleWorkspaceIds(), true)))
            ->map(fn (Membership $membership): ?User => $membership->user)
            ->filter()
            ->sortBy('name')
            ->values();
    }
}
