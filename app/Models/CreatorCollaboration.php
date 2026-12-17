<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\CreatorCollaborationStatus;
use Database\Factories\CreatorCollaborationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A creator in a campaign: the agreed fee and terms (the contract), when
 * it was signed, what has been paid, and `tracking_code`, the UTM content
 * of the creator's link. Takes the campaign's workspace.
 * `brief_sent_version` is the approved brief version the creator was
 * sent.
 */
#[Fillable(['organization_id', 'workspace_id', 'creator_campaign_id', 'creator_id', 'status', 'fee', 'terms', 'signed_on', 'tracking_code', 'amount_paid', 'paid_on', 'notes', 'created_by_user_id'])]
class CreatorCollaboration extends Model
{
    /** @use HasFactory<CreatorCollaborationFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CreatorCollaborationStatus::class,
            'fee' => 'decimal:2',
            'signed_on' => 'date',
            'amount_paid' => 'decimal:2',
            'paid_on' => 'date',
            'brief_sent_version' => 'integer',
            'brief_sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<CreatorCampaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(CreatorCampaign::class, 'creator_campaign_id');
    }

    /**
     * @return BelongsTo<Creator, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Creator::class);
    }

    /**
     * @return HasMany<CreatorDeliverable, $this>
     */
    public function deliverables(): HasMany
    {
        return $this->hasMany(CreatorDeliverable::class);
    }
}
