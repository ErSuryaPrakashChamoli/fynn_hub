<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\ContentFormat;
use App\Enums\CreatorDeliverableStatus;
use App\Enums\CreatorFileKind;
use App\Enums\CreatorPlatform;
use Database\Factories\CreatorDeliverableFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Content a creator owes in a campaign. Metrics (views, reach, engagements,
 * clicks) are kept as the creator reported them (`reported_*`) and as a
 * member checked them on the platform (`verified_*`, with who, when and
 * how); results prefer the checked figures.
 */
#[Fillable(['organization_id', 'workspace_id', 'creator_collaboration_id', 'platform', 'format', 'title', 'due_on', 'status', 'published_url', 'published_on', 'reported_views', 'reported_reach', 'reported_engagements', 'reported_clicks', 'reported_at', 'verified_views', 'verified_reach', 'verified_engagements', 'verified_clicks', 'verified_at', 'verified_by_user_id', 'verification_note'])]
class CreatorDeliverable extends Model
{
    /** @use HasFactory<CreatorDeliverableFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * The metrics kept for each piece, reported and verified.
     */
    public const array Metrics = ['views', 'reach', 'engagements', 'clicks'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform' => CreatorPlatform::class,
            'format' => ContentFormat::class,
            'status' => CreatorDeliverableStatus::class,
            'due_on' => 'date',
            'published_on' => 'date',
            'reported_views' => 'integer',
            'reported_reach' => 'integer',
            'reported_engagements' => 'integer',
            'reported_clicks' => 'integer',
            'reported_at' => 'datetime',
            'verified_views' => 'integer',
            'verified_reach' => 'integer',
            'verified_engagements' => 'integer',
            'verified_clicks' => 'integer',
            'verified_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CreatorCollaboration, $this>
     */
    public function collaboration(): BelongsTo
    {
        return $this->belongsTo(CreatorCollaboration::class, 'creator_collaboration_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }

    /**
     * The drafts the creator sent for approval, numbered from 1.
     *
     * @return HasMany<CreatorFile, $this>
     */
    public function drafts(): HasMany
    {
        return $this->hasMany(CreatorFile::class)->where('kind', CreatorFileKind::Draft);
    }

    /**
     * @return HasOne<CreatorFile, $this>
     */
    public function latestDraft(): HasOne
    {
        return $this->hasOne(CreatorFile::class)->where('kind', CreatorFileKind::Draft)->latestOfMany('version');
    }

    /**
     * Whether a member has checked the figures on the platform.
     */
    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }
}
