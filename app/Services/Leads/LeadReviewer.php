<?php

namespace App\Services\Leads;

use App\Enums\DistributionStatus;
use App\Enums\RejectionReason;
use App\Enums\ReviewReason;
use App\Enums\ReviewStatus;
use App\Enums\StatusHistoryKind;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Distribution\EligibilityPolicy;
use App\Services\Distribution\EligibilityResult;
use App\Services\Distribution\LeadDistributor;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The manual review queue. Intake puts a lead in it when its source asks for
 * review, when it scores below the organization's threshold (both hold a
 * lead that could go to the LMS), or when it cannot go to the LMS because of
 * missing details or a refused consent. A reviewer approves (the lead goes
 * to the LMS if it can) or rejects it.
 */
class LeadReviewer
{
    /**
     * Eligibility reasons that put a lead in the queue.
     *
     * @var array<string, ReviewReason>
     */
    private const array FlaggedReasons = [
        'no_valid_mobile' => ReviewReason::DataProblem,
        'no_name' => ReviewReason::DataProblem,
        'no_consent' => ReviewReason::NoConsent,
    ];

    public function __construct(
        private EligibilityPolicy $eligibility,
        private LeadDistributor $distributor,
        private LeadTimeline $timeline,
        private AuditLogger $audit,
    ) {}

    /**
     * Why an otherwise deliverable lead should wait for a reviewer, if it
     * should.
     */
    public function holdReason(Lead $lead, LeadSource $source): ?ReviewReason
    {
        if ((bool) $source->setting('review_new_leads', false)) {
            return ReviewReason::SourceRequiresReview;
        }

        $threshold = $lead->organization?->reviewQualityThreshold();

        if ($threshold !== null && $lead->quality_score !== null && $lead->quality_score < $threshold) {
            return ReviewReason::LowQuality;
        }

        return null;
    }

    /**
     * Why an undeliverable lead needs a reviewer, if it does.
     */
    public function flagReason(Lead $lead, string $eligibilityReason): ?ReviewReason
    {
        $reason = self::FlaggedReasons[$eligibilityReason] ?? null;

        if ($reason === ReviewReason::DataProblem && $lead->organization?->reviewsDataProblems() === false) {
            return null;
        }

        return $reason;
    }

    /**
     * Keep a deliverable lead out of the LMS until someone reviews it.
     */
    public function hold(Lead $lead, ReviewReason $reason): void
    {
        $previous = $lead->distribution_status?->value;

        $lead->forceFill([
            'distribution_status' => DistributionStatus::HeldForReview,
            'distribution_reason' => null,
            ...$this->pending($reason),
        ])->save();

        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Held for review', $previous, DistributionStatus::HeldForReview->value, $reason->getLabel());
    }

    /**
     * Put an undeliverable lead in the queue (its distribution status and
     * reason stay as they are).
     */
    public function flag(Lead $lead, ReviewReason $reason): void
    {
        $lead->forceFill($this->pending($reason))->save();
    }

    /**
     * A later submission made a flagged lead deliverable on its own.
     */
    public function resolveAutomatically(Lead $lead): void
    {
        if ($lead->review_status !== ReviewStatus::Pending) {
            return;
        }

        $lead->forceFill([
            'review_status' => ReviewStatus::Approved,
            'review_note' => 'Resolved by a later submission.',
            'reviewed_by_user_id' => null,
            'reviewed_at' => now(),
        ])->save();
    }

    /**
     * Approve a lead in the queue. It goes to the LMS when it can; a lead
     * whose source is not distributed stays in FynnHub. Approving a lead the
     * customer refused consent for needs a note saying why.
     *
     * @throws ValidationException
     */
    public function approve(Lead $lead, User $reviewer, ?string $note = null): ?OutboundDelivery
    {
        $this->ensurePending($lead);

        $overrideConsent = $lead->review_reason === ReviewReason::NoConsent;

        if ($overrideConsent && blank($note)) {
            throw ValidationException::withMessages(['note' => 'Say why this lead may be contacted despite the refused consent.']);
        }

        $lead->loadMissing(['contact', 'source']);
        $result = $this->eligibility->evaluate($lead, $lead->source, $lead->submissions()->oldest('id')->value('form_type'), consentOverridden: $overrideConsent);

        if (! $result->eligible && in_array($result->reason, ['no_valid_mobile', 'no_name'], true)) {
            throw ValidationException::withMessages(['lead' => EligibilityPolicy::reasonLabel($result->reason).'. Correct the details before approving.']);
        }

        return DB::transaction(function () use ($lead, $reviewer, $note, $result, $overrideConsent): ?OutboundDelivery {
            $lead->forceFill($this->decided(ReviewStatus::Approved, $reviewer, $note))->save();

            $this->audit->log('lead.review_approved', "Lead {$lead->reference} approved in review", $lead, array_filter(['note' => $note, 'consent_overridden' => $overrideConsent ?: null]), $reviewer);

            return $this->release($lead, $result);
        });
    }

    /**
     * @throws ValidationException
     */
    public function reject(Lead $lead, User $reviewer, RejectionReason $reason, ?string $note = null): void
    {
        $this->ensurePending($lead);

        DB::transaction(function () use ($lead, $reviewer, $reason, $note): void {
            $previous = $lead->distribution_status?->value;

            $lead->forceFill([
                ...$this->decided(ReviewStatus::Rejected, $reviewer, $note),
                'review_rejection_reason' => $reason,
                'distribution_status' => DistributionStatus::NotDistributable,
                'distribution_reason' => 'rejected_in_review',
            ])->save();

            $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Rejected in review', $previous, DistributionStatus::NotDistributable->value, $reason->getLabel());

            $this->audit->log('lead.review_rejected', "Lead {$lead->reference} rejected in review: {$reason->getLabel()}", $lead, array_filter(['reason' => $reason->value, 'note' => $note]), $reviewer);
        });
    }

    private function release(Lead $lead, EligibilityResult $result): ?OutboundDelivery
    {
        if ($result->eligible) {
            return $this->distributor->queue($lead);
        }

        if ($lead->distribution_status === DistributionStatus::HeldForReview || $lead->distribution_reason !== $result->reason) {
            $this->distributor->markNotDistributable($lead, (string) $result->reason);
        }

        return null;
    }

    /**
     * @throws ValidationException
     */
    private function ensurePending(Lead $lead): void
    {
        if ($lead->review_status !== ReviewStatus::Pending) {
            throw ValidationException::withMessages(['lead' => 'This lead is not waiting for review.']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function pending(ReviewReason $reason): array
    {
        return [
            'review_status' => ReviewStatus::Pending,
            'review_reason' => $reason,
            'review_rejection_reason' => null,
            'review_note' => null,
            'reviewed_by_user_id' => null,
            'reviewed_at' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decided(ReviewStatus $status, User $reviewer, ?string $note): array
    {
        return [
            'review_status' => $status,
            'review_note' => blank($note) ? null : $note,
            'reviewed_by_user_id' => $reviewer->getKey(),
            'reviewed_at' => now(),
        ];
    }
}
