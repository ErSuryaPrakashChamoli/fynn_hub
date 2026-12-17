<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\DeliverableKind;
use App\Enums\DeliverableStatus;
use Database\Factories\DeliverableFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A unit of work owed to a client in a month. Its status changes only
 * through DeliveryTracker, which enforces the allowed transitions, counts
 * revisions and tells the people involved.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'service_agreement_id', 'kind', 'title', 'description', 'period_start', 'due_on', 'estimated_hours', 'status',
    'assigned_to_user_id', 'revision_count', 'last_feedback', 'completed_at', 'approved_at', 'approved_by_user_id', 'published_at',
    'published_url', 'cancelled_at', 'cancel_reason',
])]
class Deliverable extends Model
{
    /** @use HasFactory<DeliverableFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DeliverableKind::class,
            'status' => DeliverableStatus::class,
            'period_start' => 'date',
            'due_on' => 'date',
            'estimated_hours' => 'decimal:2',
            'revision_count' => 'integer',
            'completed_at' => 'datetime',
            'approved_at' => 'datetime',
            'published_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function isOverdue(): bool
    {
        return $this->status->isOutstanding() && $this->due_on !== null && $this->due_on->lt(today());
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOverdue(Builder $query): void
    {
        $query->whereIn('status', DeliverableStatus::outstanding())->whereDate('due_on', '<', today());
    }

    /**
     * @return BelongsTo<ServiceAgreement, $this>
     */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(ServiceAgreement::class, 'service_agreement_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * @return HasMany<ContentItem, $this>
     */
    public function contentItems(): HasMany
    {
        return $this->hasMany(ContentItem::class);
    }
}
