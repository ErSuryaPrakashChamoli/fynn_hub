<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Enums\AssignmentStatus;
use App\Enums\DistributionStatus;
use App\Enums\IntegrationType;
use App\Enums\LeadChannel;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\RejectionReason;
use App\Enums\ReviewReason;
use App\Enums\ReviewStatus;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A lead in the Central Lead Repository. `central_lead_id` (ULID) is the
 * identifier shared with the website and the LMS; `reference` (FH-YY-NNNNNN)
 * is the human-readable one. Source and LMS identifiers are kept separately.
 */
#[Fillable(['organization_id', 'workspace_id',
    'reference', 'contact_id', 'lead_source_id', 'loan_product_id', 'channel', 'customer_name', 'product_name',
    'requested_amount', 'city', 'state', 'pincode', 'employment_type', 'monthly_income', 'company_name',
    'business_name', 'extra', 'external_source_id', 'website_lead_id', 'meta_lead_id', 'lms_record_type',
    'lms_record_id', 'lms_scope', 'distribution_status', 'distribution_reason', 'assignment_status', 'lms_accepted_at', 'lms_milestone',
    'lms_outcome', 'lms_status_label', 'lms_synced_at', 'submissions_count', 'source_created_at',
    'received_at', 'last_submission_at', 'quality_score', 'quality_factors', 'review_status', 'review_reason',
    'review_rejection_reason', 'review_note', 'reviewed_by_user_id', 'reviewed_at',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['central_lead_id'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => LeadChannel::class,
            'lms_scope' => 'integer',
            'requested_amount' => 'decimal:2',
            'monthly_income' => 'decimal:2',
            'extra' => 'array',
            'distribution_status' => DistributionStatus::class,
            'assignment_status' => AssignmentStatus::class,
            'lms_milestone' => LmsMilestone::class,
            'lms_outcome' => LmsOutcome::class,
            'lms_accepted_at' => 'datetime',
            'lms_synced_at' => 'datetime',
            'submissions_count' => 'integer',
            'source_created_at' => 'datetime',
            'received_at' => 'datetime',
            'last_submission_at' => 'datetime',
            'quality_score' => 'integer',
            'quality_factors' => 'array',
            'review_status' => ReviewStatus::class,
            'review_reason' => ReviewReason::class,
            'review_rejection_reason' => RejectionReason::class,
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * Add an entry to the changes feed the website polls.
     */
    public function recordUpdate(string $type): void
    {
        $this->updates()->create(['type' => $type]);
    }

    /**
     * The ad click and analytics identifiers that came with the lead's
     * submissions, the latest submission's first.
     *
     * @return array<string, string>
     */
    public function clickIds(): array
    {
        $found = [];

        foreach ($this->attributions()->whereNotNull('click_ids')->orderByDesc('id')->pluck('click_ids') as $clickIds) {
            $found += is_array($clickIds) ? array_filter($clickIds, 'is_string') : [];
        }

        return $found;
    }

    /**
     * Whether the person behind the lead had their data erased.
     */
    public function isErased(): bool
    {
        return $this->contact?->isErased() === true;
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * @return BelongsTo<LeadSource, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /**
     * @return BelongsTo<LoanProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(LoanProduct::class, 'loan_product_id');
    }

    /**
     * @return HasMany<LeadSubmission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(LeadSubmission::class);
    }

    /**
     * @return HasMany<LeadAttribution, $this>
     */
    public function attributions(): HasMany
    {
        return $this->hasMany(LeadAttribution::class);
    }

    /**
     * The attribution of the submission that created the lead.
     *
     * @return HasOne<LeadAttribution, $this>
     */
    public function firstAttribution(): HasOne
    {
        return $this->hasOne(LeadAttribution::class)->oldestOfMany();
    }

    /**
     * The attribution of the most recent submission that carried one.
     *
     * @return HasOne<LeadAttribution, $this>
     */
    public function latestAttribution(): HasOne
    {
        return $this->hasOne(LeadAttribution::class)->latestOfMany();
    }

    /**
     * @return HasMany<ConsentRecord, $this>
     */
    public function consentRecords(): HasMany
    {
        return $this->hasMany(ConsentRecord::class);
    }

    /**
     * The person's whole consent history, from this lead and any other.
     *
     * @return HasMany<ConsentRecord, $this>
     */
    public function contactConsentRecords(): HasMany
    {
        return $this->hasMany(ConsentRecord::class, 'contact_id', 'contact_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    /**
     * @return HasMany<LeadStatusChange, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(LeadStatusChange::class);
    }

    /**
     * @return HasMany<OutboundDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(OutboundDelivery::class);
    }

    /**
     * @return HasOne<LeadLmsState, $this>
     */
    public function lmsState(): HasOne
    {
        return $this->hasOne(LeadLmsState::class);
    }

    /**
     * Whose LMS the lead belongs with now: 0 the organization's, otherwise
     * the client whose own LMS it is. The LMS that accepted a lead keeps it
     * (`lms_scope`), also when its client gets an LMS of its own later; one
     * no LMS holds yet goes to its client's own, or the organization's.
     */
    public function currentLmsScope(): int
    {
        return $this->lms_record_id !== null ? (int) $this->lms_scope : IntegrationConnection::scopeOf(IntegrationType::Lms, $this->workspace_id);
    }

    /**
     * Leads served by one connection: the organization's (scope 0) or a
     * client's own.
     *
     * @param  Builder<self>  $query
     */
    public function scopeServedBy(Builder $query, IntegrationType $type, int $scope): void
    {
        $ofClients = fn (Builder $query): Builder => $scope === 0
            ? $query->whereNotIn('leads.workspace_id', IntegrationConnection::query()->select('workspace_id')->where('type', $type)->whereNotNull('workspace_id'))
            : $query->where('leads.workspace_id', $scope);

        if ($type !== IntegrationType::Lms) {
            $ofClients($query);

            return;
        }

        $query->where(fn (Builder $query): Builder => $query
            ->where(fn (Builder $query): Builder => $query->whereNotNull('leads.lms_record_id')->where('leads.lms_scope', $scope))
            ->orWhere(fn (Builder $query): Builder => $ofClients($query->whereNull('leads.lms_record_id'))));
    }

    /**
     * @return HasMany<LeadUpdate, $this>
     */
    public function updates(): HasMany
    {
        return $this->hasMany(LeadUpdate::class);
    }

    /**
     * @return HasMany<InboundMessage, $this>
     */
    public function inboundMessages(): HasMany
    {
        return $this->hasMany(InboundMessage::class);
    }

    /**
     * @return HasMany<DistributionDecision, $this>
     */
    public function distributionDecisions(): HasMany
    {
        return $this->hasMany(DistributionDecision::class);
    }

    /**
     * @return HasOne<DistributionDecision, $this>
     */
    public function latestDistributionDecision(): HasOne
    {
        return $this->hasOne(DistributionDecision::class)->latestOfMany();
    }

    /**
     * @return HasMany<LeadPoolEntry, $this>
     */
    public function poolEntries(): HasMany
    {
        return $this->hasMany(LeadPoolEntry::class);
    }
}
