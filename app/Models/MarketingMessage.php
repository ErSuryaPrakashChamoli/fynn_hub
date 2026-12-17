<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\EmailFeedbackType;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\SkipReason;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One message to one person: sent, skipped (with the reason) or failed.
 * The address it went to is kept encrypted, as it was at sending time.
 */
#[Fillable(['organization_id', 'workspace_id', 'campaign_id', 'workflow_run_id', 'workflow_step', 'contact_id', 'lead_id', 'channel', 'purpose', 'recipient', 'status', 'skip_reason', 'provider', 'provider_message_id', 'error', 'attempts', 'not_before', 'sent_at', 'delivered_at', 'read_at', 'replied_at'])]
#[Hidden(['recipient'])]
class MarketingMessage extends Model
{
    use BelongsToOrganization, BelongsToWorkspace;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => MessageChannel::class,
            'purpose' => MessagePurpose::class,
            'status' => MarketingMessageStatus::class,
            'skip_reason' => SkipReason::class,
            'recipient' => 'encrypted',
            'not_before' => 'datetime',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'replied_at' => 'datetime',
            'first_clicked_at' => 'datetime',
            'feedback' => EmailFeedbackType::class,
            'feedback_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<MarketingClick, $this>
     */
    public function clicks(): HasMany
    {
        return $this->hasMany(MarketingClick::class);
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * @return BelongsTo<WorkflowRun, $this>
     */
    public function workflowRun(): BelongsTo
    {
        return $this->belongsTo(WorkflowRun::class);
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
