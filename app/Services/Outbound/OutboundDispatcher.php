<?php

namespace App\Services\Outbound;

use App\Enums\DeliveryTarget;
use App\Jobs\SendOutboundDelivery;
use App\Models\ConversionDestination;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Models\OutboundDelivery;
use App\Support\Tenancy\TenantContext;

/**
 * Starts delivery of outbox rows whose target is switched on for the row's
 * organization. A delivery for a target that is off simply waits in the
 * outbox (status "pending"); conversions for a destination that is
 * switched off are cancelled when it is switched off.
 */
class OutboundDispatcher
{
    /**
     * Whether the target is connected: the LMS or website the given lead
     * goes to (never without a lead), or a conversion platform any of the
     * current organization's clients reports to.
     */
    public function isEnabled(DeliveryTarget $target, ?Lead $lead = null): bool
    {
        return match ($target) {
            DeliveryTarget::Lms, DeliveryTarget::Website => $lead !== null && IntegrationConnection::forLead($target->integrationType(), $lead)?->isUsable() === true,
            DeliveryTarget::Ga4, DeliveryTarget::MetaConversions, DeliveryTarget::GoogleAdsConversions => ConversionDestination::query()
                ->where('platform', $target->conversionPlatform())
                ->where('is_active', true)
                ->exists(),
        };
    }

    public function dispatch(OutboundDelivery $delivery): bool
    {
        return TenantContext::run($delivery->organization_id, function () use ($delivery): bool {
            if (! $delivery->status->isDue() || ! $this->isEnabled($delivery->target, $delivery->lead)) {
                return false;
            }

            SendOutboundDelivery::dispatch($delivery->getKey())->onQueue($delivery->target->queue());

            return true;
        });
    }
}
