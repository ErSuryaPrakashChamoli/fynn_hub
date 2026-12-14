<?php

namespace App\Services\Outbound;

use App\Enums\DeliveryTarget;
use App\Jobs\SendOutboundDelivery;
use App\Models\OutboundDelivery;
use App\Services\Lms\LmsClient;

/**
 * Starts delivery of outbox rows whose target is switched on. A delivery for
 * a target that is off simply waits in the outbox (status "pending").
 */
class OutboundDispatcher
{
    public function __construct(private LmsClient $lms) {}

    public function isEnabled(DeliveryTarget $target): bool
    {
        return match ($target) {
            DeliveryTarget::Lms => (bool) config('fynnhub.lms.enabled') && $this->lms->isConfigured(),
            DeliveryTarget::Website => (bool) config('fynnhub.website.status_push.enabled') && filled(config('fynnhub.website.status_push.url')),
        };
    }

    public function dispatch(OutboundDelivery $delivery): bool
    {
        if (! $delivery->status->isDue() || ! $this->isEnabled($delivery->target)) {
            return false;
        }

        SendOutboundDelivery::dispatch($delivery->getKey())->onQueue($delivery->target->queue());

        return true;
    }
}
