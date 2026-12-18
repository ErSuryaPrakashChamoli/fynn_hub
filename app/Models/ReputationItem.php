<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ReplyTarget;
use App\Enums\ReputationKind;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use Database\Factories\ReputationItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A review or mention of a client. `sentiment_source` says where its
 * sentiment came from: the star rating, the words used (an estimate), or a
 * member. A response is due by `response_due_at` while it is open. A
 * mention that named only a competitor's tracked terms when it arrived
 * keeps that competitor in `competitor` and needs no response. A comment
 * read from Facebook or Instagram has a `reply_target`: its approved reply
 * can be posted from FLI.
 */
#[Fillable(['organization_id', 'workspace_id', 'reputation_source_id', 'kind', 'external_id', 'fingerprint', 'author_name', 'rating', 'title', 'body', 'url', 'channel', 'reply_target', 'competitor', 'published_at', 'sentiment', 'sentiment_source', 'status', 'response_due_at', 'assigned_user_id', 'reply_draft', 'reply_draft_by_ai', 'drafted_by_user_id', 'approved_by_user_id', 'approved_at', 'reply', 'responded_at', 'responded_by_user_id', 'closed_reason', 'created_by_user_id'])]
class ReputationItem extends Model
{
    /** @use HasFactory<ReputationItemFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    public const string SentimentFromRating = 'rating';

    public const string SentimentFromWords = 'words';

    public const string SentimentFromMember = 'member';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => ReputationKind::class,
            'reply_target' => ReplyTarget::class,
            'rating' => 'integer',
            'published_at' => 'datetime',
            'sentiment' => Sentiment::class,
            'status' => ReputationStatus::class,
            'response_due_at' => 'datetime',
            'reply_draft_by_ai' => 'boolean',
            'approved_at' => 'datetime',
            'responded_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ReputationSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ReputationSource::class, 'reputation_source_id');
    }

    /**
     * The tracked terms the item contains.
     *
     * @return BelongsToMany<ListeningTerm, $this>
     */
    public function terms(): BelongsToMany
    {
        return $this->belongsToMany(ListeningTerm::class, 'listening_matches')->withTimestamps();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function draftedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'drafted_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function respondedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responded_by_user_id');
    }

    /**
     * Open items whose response is past due.
     *
     * @param  Builder<ReputationItem>  $query
     */
    public function scopeOverdue(Builder $query): void
    {
        $query->whereIn('status', ReputationStatus::open())->where('response_due_at', '<', now());
    }

    public function isOverdue(): bool
    {
        return $this->status->isOpen() && $this->response_due_at !== null && $this->response_due_at->isPast();
    }
}
