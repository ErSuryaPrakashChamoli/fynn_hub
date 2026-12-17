<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\CreatorBriefStatus;
use App\Enums\CreatorCampaignStatus;
use App\Enums\CreatorFileKind;
use Database\Factories\CreatorCampaignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * A client's campaign with creators. `tracking_code` is the UTM campaign
 * of every creator link in it; `budget` and fees are in `currency`. The
 * brief for its creators (`brief`, `brief_disclosure`) carries a version
 * raised on every change and is sent only once approved.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'objective', 'status', 'starts_on', 'ends_on', 'budget', 'currency', 'tracking_code', 'landing_url', 'created_by_user_id'])]
class CreatorCampaign extends Model
{
    /** @use HasFactory<CreatorCampaignFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CreatorCampaignStatus::class,
            'starts_on' => 'date',
            'ends_on' => 'date',
            'budget' => 'decimal:2',
            'brief_status' => CreatorBriefStatus::class,
            'brief_version' => 'integer',
            'brief_approved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function briefApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'brief_approved_by_user_id');
    }

    /**
     * @return HasMany<CreatorFile, $this>
     */
    public function briefFiles(): HasMany
    {
        return $this->hasMany(CreatorFile::class)->where('kind', CreatorFileKind::Brief);
    }

    /**
     * @return HasMany<CreatorCollaboration, $this>
     */
    public function collaborations(): HasMany
    {
        return $this->hasMany(CreatorCollaboration::class);
    }

    /**
     * @return HasManyThrough<CreatorDeliverable, CreatorCollaboration, $this>
     */
    public function deliverables(): HasManyThrough
    {
        return $this->hasManyThrough(CreatorDeliverable::class, CreatorCollaboration::class);
    }
}
