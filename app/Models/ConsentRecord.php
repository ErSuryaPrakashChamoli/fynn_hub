<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use Database\Factories\ConsentRecordFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in a person's consent ledger. Records are never edited: a
 * change of mind is a new record, and the latest one counts.
 */
#[Fillable(['organization_id', 'contact_id', 'lead_id', 'lead_submission_id', 'purpose', 'channel', 'status', 'source', 'wording', 'evidence', 'captured_at', 'recorded_by_user_id'])]
class ConsentRecord extends Model
{
    /** @use HasFactory<ConsentRecordFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'purpose' => ConsentPurpose::class,
            'channel' => ConsentChannel::class,
            'status' => ConsentStatus::class,
            'source' => ConsentSource::class,
            'evidence' => 'array',
            'captured_at' => 'datetime',
        ];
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

    /**
     * @return BelongsTo<LeadSubmission, $this>
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(LeadSubmission::class, 'lead_submission_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }
}
