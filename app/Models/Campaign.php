<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\CampaignStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use Database\Factories\CampaignFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One template sent once to one audience, now or at a scheduled time. Each
 * person gets at most one message per campaign.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'channel', 'purpose', 'message_template_id', 'audience_segment_id', 'status', 'scheduled_for', 'created_by_user_id', 'scheduled_by_user_id'])]
class Campaign extends Model
{
    /** @use HasFactory<CampaignFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => MessageChannel::class,
            'purpose' => MessagePurpose::class,
            'status' => CampaignStatus::class,
            'scheduled_for' => 'datetime',
            'started_at' => 'datetime',
            'audience_built_at' => 'datetime',
            'next_run_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<MessageTemplate, $this>
     */
    public function template(): BelongsTo
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }

    /**
     * @return BelongsTo<AudienceSegment, $this>
     */
    public function segment(): BelongsTo
    {
        return $this->belongsTo(AudienceSegment::class, 'audience_segment_id');
    }

    /**
     * @return HasMany<MarketingMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(MarketingMessage::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
