<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ContentFormat;
use App\Enums\ContentStage;
use Database\Factories\ContentItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A piece of content in production for a client: brief, format, target
 * platforms, planned publication date, people, the current draft and its
 * assets. Each submission for review is kept as a version; production
 * tasks split the work between people.
 *
 * `platforms`: list of ContentPlatform values.
 * `asset_ids`: ids of the client's assets used by the current draft.
 */
#[Fillable([
    'organization_id', 'workspace_id', 'brand_id', 'deliverable_id', 'title', 'format', 'stage', 'objective', 'brief', 'platforms',
    'body', 'asset_ids', 'planned_publish_on', 'due_on', 'assigned_to_user_id', 'reviewer_user_id', 'requires_client_approval',
    'created_by_user_id',
])]
class ContentItem extends Model
{
    /** @use HasFactory<ContentItemFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => ContentFormat::class,
            'stage' => ContentStage::class,
            'platforms' => 'array',
            'asset_ids' => 'array',
            'planned_publish_on' => 'date',
            'due_on' => 'date',
            'requires_client_approval' => 'boolean',
            'current_version' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    public function isOverdue(): bool
    {
        return $this->due_on !== null && $this->due_on->lt(today()) && in_array($this->stage, ContentStage::active(), true);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeVisibleToClient(Builder $query): void
    {
        $query->whereIn('stage', ContentStage::clientVisible());
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return BelongsTo<Deliverable, $this>
     */
    public function deliverable(): BelongsTo
    {
        return $this->belongsTo(Deliverable::class);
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
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    /**
     * @return HasMany<ContentVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(ContentVersion::class);
    }

    /**
     * @return HasMany<ContentTask, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(ContentTask::class);
    }

    /**
     * @return HasMany<ContentReview, $this>
     */
    public function reviews(): HasMany
    {
        return $this->hasMany(ContentReview::class);
    }

    /**
     * @return HasMany<ContentVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ContentVariant::class);
    }

    /**
     * @return HasMany<Publication, $this>
     */
    public function publications(): HasMany
    {
        return $this->hasMany(Publication::class);
    }
}
