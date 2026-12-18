<?php

namespace App\Services\Lms;

use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\StatusHistoryKind;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Services\Leads\LeadTimeline;
use Carbon\CarbonInterface;

/**
 * Applies what the LMS reports to a lead: acceptance, milestones (forward
 * only) and outcomes (which may change at any time).
 */
class LmsStateUpdater
{
    public function __construct(private LeadTimeline $timeline) {}

    public function state(Lead $lead): LeadLmsState
    {
        return LeadLmsState::query()->firstOrCreate(['lead_id' => $lead->getKey()]);
    }

    /**
     * The LMS accepted the lead (201, or 200 for a replay). The lead stays
     * with that LMS from now on.
     *
     * @param  list<string>  $warnings
     */
    public function markAccepted(Lead $lead, ?string $recordType, ?string $recordId, array $warnings = []): void
    {
        $this->state($lead)->fill([
            'lms_record_type' => $recordType,
            'lms_record_id' => $recordId,
            'synced_at' => now(),
        ])->save();

        $previous = $lead->distribution_status?->value;

        $lead->forceFill([
            'lms_scope' => $lead->currentLmsScope(),
            'distribution_status' => DistributionStatus::Delivered,
            'distribution_reason' => null,
            'lms_record_type' => $recordType,
            'lms_record_id' => $recordId,
            'lms_accepted_at' => $lead->lms_accepted_at ?? now(),
            'lms_synced_at' => now(),
        ])->save();

        $this->timeline->record(
            $lead,
            StatusHistoryKind::Distribution,
            'Accepted by the LMS',
            $previous,
            DistributionStatus::Delivered->value,
            $warnings === [] ? 'LMS record '.$recordId : 'LMS record '.$recordId.'. Warnings: '.implode('; ', $warnings),
        );

        // The distribution entry above already records the acceptance.
        if (LmsMilestone::LmsAccepted->isAfter($lead->lms_milestone)) {
            $lead->forceFill(['lms_milestone' => LmsMilestone::LmsAccepted, 'lms_status_label' => 'Accepted by LMS'])->save();
        }
    }

    /**
     * The LMS already holds this customer (409).
     */
    public function markDuplicate(Lead $lead, ?string $recordType, ?string $recordId): void
    {
        if ($recordId !== null) {
            $this->state($lead)->fill(['lms_record_type' => $recordType, 'lms_record_id' => $recordId, 'synced_at' => now()])->save();
        }

        $previous = $lead->distribution_status?->value;

        $lead->forceFill([
            'lms_scope' => $lead->currentLmsScope(),
            'distribution_status' => DistributionStatus::DuplicateInLms,
            'lms_record_type' => $recordType ?? $lead->lms_record_type,
            'lms_record_id' => $recordId ?? $lead->lms_record_id,
            'lms_synced_at' => now(),
        ])->save();

        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Already in the LMS', $previous, DistributionStatus::DuplicateInLms->value, $recordId === null ? null : 'Existing LMS record '.$recordId);
    }

    /**
     * @param  list<string>  $reasonCodes
     */
    public function markRejected(Lead $lead, array $reasonCodes, ?string $message): void
    {
        $previous = $lead->distribution_status?->value;
        $reason = $reasonCodes === [] ? ($message ?? 'rejected') : implode(', ', $reasonCodes);

        $lead->forceFill(['distribution_status' => DistributionStatus::RejectedByLms, 'distribution_reason' => mb_substr($reason, 0, 250)])->save();

        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Rejected by the LMS', $previous, DistributionStatus::RejectedByLms->value, $message ?? $reason);
    }

    public function markFailed(Lead $lead, string $reason): void
    {
        $previous = $lead->distribution_status?->value;

        $lead->forceFill(['distribution_status' => DistributionStatus::Failed, 'distribution_reason' => mb_substr($reason, 0, 250)])->save();

        $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Delivery to the LMS failed', $previous, DistributionStatus::Failed->value, $reason);
    }

    /**
     * Move the lead to a milestone if it is further than its current one.
     * Returns whether it moved.
     */
    public function advance(Lead $lead, LmsMilestone $milestone, string $label, ?string $eventId = null, ?CarbonInterface $occurredAt = null): bool
    {
        if (! $milestone->isAfter($lead->lms_milestone)) {
            return false;
        }

        $previous = $lead->lms_milestone?->value;

        $lead->forceFill(['lms_milestone' => $milestone, 'lms_status_label' => $label, 'lms_synced_at' => now()])->save();

        $this->timeline->record($lead, StatusHistoryKind::Lms, $label, $previous, $milestone->value, null, $eventId, $occurredAt);

        return true;
    }

    /**
     * Set (or clear) the lead's outcome. Returns whether it changed.
     */
    public function setOutcome(Lead $lead, ?LmsOutcome $outcome, string $label, ?string $eventId = null, ?CarbonInterface $occurredAt = null): bool
    {
        if ($lead->lms_outcome === $outcome) {
            return false;
        }

        $previous = $lead->lms_outcome?->value;

        $lead->forceFill(['lms_outcome' => $outcome, 'lms_status_label' => $label, 'lms_synced_at' => now()])->save();

        $this->timeline->record($lead, StatusHistoryKind::Lms, $label, $previous, $outcome?->value ?? 'reopened', null, $eventId, $occurredAt);

        return true;
    }
}
