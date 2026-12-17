<?php

namespace App\Services\Outbound;

use App\Enums\DeliveryTarget;
use App\Jobs\SendOutboundDelivery;
use App\Models\ConversionDestination;
use App\Models\OutboundDelivery;
use App\Services\Lms\LmsClient;
use App\Services\Website\WebsiteStatusClient;
use App\Support\Tenancy\TenantContext;

/**
 * Starts delivery of outbox rows whose target is switched on for the row's
 * organization. A delivery for a target that is off simply waits in the
 * outbox (status "pending"); conversions for a destination that is
 * switched off are cancelled when it is switched off.
 */
class OutboundDispatcher
{
    public function __construct(private LmsClient $lms) {}

    /**
     * Whether the target is connected for the current organization. A
     * conversion platform is, when any of its clients reports to it.
     */
    public function isEnabled(DeliveryTarget $target): bool
    {
        return match ($target) {
            DeliveryTarget::Lms => $this->lms->isConfigured(),
            DeliveryTarget::Website => WebsiteStatusClient::connection() !== null,
            DeliveryTarget::Ga4, DeliveryTarget::MetaConversions, DeliveryTarget::GoogleAdsConversions => ConversionDestination::query()
                ->where('platform', $target->conversionPlatform())
                ->where('is_active', true)
                ->exists(),
        };
    }

    public function dispatch(OutboundDelivery $delivery): bool
    {
        return TenantContext::run($delivery->organization_id, function () use ($delivery): bool {
            if (! $delivery->status->isDue() || ! $this->isEnabled($delivery->target)) {
                return false;
            }

            SendOutboundDelivery::dispatch($delivery->getKey())->onQueue($delivery->target->queue());

            return true;
        });
    }
}
