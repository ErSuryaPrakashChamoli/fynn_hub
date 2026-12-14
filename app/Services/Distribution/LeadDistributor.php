<?php

namespace App\Services\Distribution;

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\DistributionStatus;
use App\Enums\StatusHistoryKind;
use App\Models\Lead;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Leads\LeadTimeline;
use App\Services\Lms\LmsPayloadBuilder;

/**
 * Puts a lead in the outbox for the LMS. The delivery's idempotency key is
 * fixed per lead, so a lead can never be queued (or created in the LMS) twice.
 * Who should work it is decided by DistributionEngine just before the first
 * send (DeliveryProcessor).
 */
class LeadDistributor
{
    public function __construct(
        private LmsPayloadBuilder $payloads,
        private LeadTimeline $timeline,
        private AuditLogger $audit,
    ) {}

    public static function idempotencyKey(Lead $lead): string
    {
        return 'fynnhub:'.$lead->central_lead_id.':lead.create';
    }

    /**
     * Puts the lead in the outbox. Routing happens when the delivery is first
     * processed (in the queue), so intake never waits for the LMS.
     */
    public function queue(Lead $lead): OutboundDelivery
    {
        $delivery = OutboundDelivery::query()->firstOrCreate(
            ['idempotency_key' => self::idempotencyKey($lead)],
            [
                'target' => DeliveryTarget::Lms,
                'lead_id' => $lead->getKey(),
                'event' => 'lead.create',
                'payload' => $this->payloads->build($lead),
                'status' => DeliveryStatus::Pending,
            ],
        );

        if ($delivery->wasRecentlyCreated) {
            $previous = $lead->distribution_status?->value;

            $lead->forceFill(['distribution_status' => DistributionStatus::Pending, 'distribution_reason' => null])->save();

            $this->timeline->record($lead, StatusHistoryKind::Distribution, 'Queued for delivery to the LMS', $previous, DistributionStatus::Pending->value);
        }

        return $delivery;
    }

    /**
     * An operator may override a policy decision (source or form type not
     * distributed), but never send a lead the LMS cannot work: it still
     * needs a valid mobile number and a name.
     */
    public function canQueueManually(Lead $lead): bool
    {
        return $lead->distribution_status === DistributionStatus::NotDistributable
            && $lead->contact?->mobile_hash !== null
            && filled($lead->customer_name)
            && ! $lead->deliveries()->where('target', DeliveryTarget::Lms)->exists();
    }

    public function queueManually(Lead $lead, User $user, string $note): OutboundDelivery
    {
        $delivery = $this->queue($lead);

        $this->audit->log('lead.queued_manually', "Lead {$lead->reference} queued for the LMS manually", $lead, ['note' => $note], $user);

        return $delivery;
    }

    public function markNotDistributable(Lead $lead, string $reason): void
    {
        $lead->forceFill(['distribution_status' => DistributionStatus::NotDistributable, 'distribution_reason' => $reason])->save();

        $this->timeline->record(
            $lead,
            StatusHistoryKind::Distribution,
            'Not sent to the LMS',
            null,
            DistributionStatus::NotDistributable->value,
            EligibilityPolicy::reasonLabel($reason),
        );
    }
}
