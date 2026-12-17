<?php

namespace App\Listeners;

use App\Enums\ConversionStage;
use App\Events\LeadStatusChanged;
use App\Services\Conversions\ConversionQueue;
use App\Support\Tenancy\TenantContext;

/**
 * Reports a lead's arrival and its sales milestones to the client's
 * conversion destinations (GA4, Meta), for people who agreed to it.
 */
class QueueConversions
{
    public function __construct(private ConversionQueue $queue) {}

    public function handle(LeadStatusChanged $event): void
    {
        $stage = ConversionStage::fromChange($event->change);

        if ($stage === null) {
            return;
        }

        TenantContext::run($event->lead->organization_id, fn (): int => $this->queue->queue($event->lead, $stage, $event->change->occurred_at));
    }
}
