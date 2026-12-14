<?php

namespace App\Services\Intake;

use App\Models\Lead;
use App\Models\LeadSubmission;
use App\Models\OutboundDelivery;

final readonly class IntakeResult
{
    /**
     * @param  list<OutboundDelivery>  $deliveries  deliveries queued by this intake
     */
    public function __construct(
        public Lead $lead,
        public LeadSubmission $submission,
        public bool $created,
        public bool $alreadyReceived = false,
        public array $deliveries = [],
    ) {}

    public function isDuplicate(): bool
    {
        return ! $this->created;
    }
}
