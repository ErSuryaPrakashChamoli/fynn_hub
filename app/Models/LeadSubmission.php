<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use Database\Factories\LeadSubmissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One arrival of a lead from a source. A repeat inside the duplicate window
 * is a submission on the existing lead, flagged `is_duplicate`.
 */
#[Fillable(['lead_id', 'lead_source_id', 'inbound_message_id', 'external_id', 'event', 'form_type', 'form_name', 'is_duplicate', 'payload', 'submitted_at', 'received_at'])]
#[Hidden(['payload'])]
class LeadSubmission extends Model
{
    /** @use HasFactory<LeadSubmissionFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_duplicate' => 'boolean',
            'payload' => 'encrypted:array',
            'submitted_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Lead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return BelongsTo<InboundMessage, $this>
     */
    public function inboundMessage(): BelongsTo
    {
        return $this->belongsTo(InboundMessage::class);
    }

    /**
     * @return HasOne<LeadAttribution, $this>
     */
    public function attribution(): HasOne
    {
        return $this->hasOne(LeadAttribution::class);
    }
}
