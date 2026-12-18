<?php

namespace App\Services\Conversions;

use App\Enums\AlertSeverity;
use App\Enums\ConsentPurpose;
use App\Enums\ConversionPlatform;
use App\Enums\ConversionStage;
use App\Enums\DeliveryStatus;
use App\Enums\Integration;
use App\Models\ConversionDestination;
use App\Models\Lead;
use App\Models\OutboundDelivery;
use App\Services\Consent\ConsentLedger;
use App\Services\Monitoring\AlertManager;
use App\Support\PhoneNumber;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;

/**
 * Sends one queued conversion. Everything is checked again at the moment
 * of sending: the destination must still be on and still receive the
 * stage, the person must not have been erased, and their latest answer
 * about sharing with ad platforms must still be yes. Otherwise nothing is
 * sent and the delivery is cancelled. An event older than the platform
 * takes is refused without sending.
 */
class ConversionForwarder
{
    public function __construct(
        private Container $container,
        private ConsentLedger $consents,
        private AlertManager $alerts,
    ) {}

    public function sender(ConversionPlatform $platform): ConversionSender
    {
        return match ($platform) {
            ConversionPlatform::Ga4 => $this->container->make(Ga4Sender::class),
            ConversionPlatform::Meta => $this->container->make(MetaConversionsSender::class),
            ConversionPlatform::GoogleAds => $this->container->make(GoogleAdsConversionsSender::class),
        };
    }

    public function send(OutboundDelivery $delivery): ConversionAnswer
    {
        $destination = ConversionDestination::query()->find(data_get($delivery->payload, 'destination_id'));
        $stage = ConversionStage::tryFrom((string) data_get($delivery->payload, 'stage'));
        $lead = $delivery->lead;

        if ($destination === null || $stage === null || $lead === null) {
            return ConversionAnswer::cancelled('Not sent: the destination or the lead no longer exists.');
        }

        $event = $this->event($delivery, $destination, $stage, $lead);

        return $event instanceof ConversionAnswer ? $event : $this->sender($destination->platform)->send($event);
    }

    /**
     * Raise an alert when a conversion could not be reported at all, and
     * clear it once one gets through again.
     */
    public function settled(OutboundDelivery $delivery, DeliveryStatus $outcome): void
    {
        $destination = ConversionDestination::query()->find(data_get($delivery->payload, 'destination_id'));

        if ($destination === null) {
            return;
        }

        $key = 'conversions.failed.'.$destination->getKey();

        match ($outcome) {
            DeliveryStatus::Failed => $this->alerts->raise(
                $key,
                AlertSeverity::Warning,
                'Conversions could not be reported',
                $destination->label().': '.$delivery->last_error,
                $destination->platform === ConversionPlatform::Meta ? Integration::Meta : Integration::Google,
                ['conversion_destination' => $destination->getKey(), 'delivery' => $delivery->uuid],
            ),
            DeliveryStatus::Delivered => $this->alerts->resolve($key, 'A later conversion was reported.'),
            default => null,
        };
    }

    /**
     * The event to send, or why nothing is sent.
     */
    public function event(OutboundDelivery $delivery, ConversionDestination $destination, ConversionStage $stage, Lead $lead): ConversionEvent|ConversionAnswer
    {
        $contact = $lead->contact;
        $eventName = $destination->eventFor($stage);
        $occurredAt = CarbonImmutable::parse((string) data_get($delivery->payload, 'occurred_at'));
        $maxAgeHours = $destination->platform->maxEventAgeHours();

        return match (true) {
            ! $destination->is_active => ConversionAnswer::cancelled('Not sent: reporting to '.$destination->label().' was switched off.'),
            $eventName === null => ConversionAnswer::cancelled('Not sent: '.$destination->label().' no longer receives the '.$stage->getLabel().' stage.'),
            $contact === null || $contact->isErased() => ConversionAnswer::cancelled('Not sent: the person\'s details were erased.'),
            ! $this->consents->grants($contact, ConsentPurpose::AdMeasurement) => ConversionAnswer::cancelled('Not sent: the person no longer agrees to sharing with ad platforms.'),
            $occurredAt->lt(now()->subHours($maxAgeHours)) => ConversionAnswer::rejected('Not sent: '.$destination->platform->getLabel().' takes events at most '.$maxAgeHours.' hours old, and this stage was reached on '.$occurredAt->toDayDateTimeString().' (UTC).'),
            default => new ConversionEvent(
                destination: $destination,
                stage: $stage,
                eventName: $eventName,
                eventId: (string) $delivery->uuid,
                occurredAt: $occurredAt,
                leadReceivedAt: CarbonImmutable::parse($lead->received_at ?? $lead->created_at),
                leadKey: (string) $lead->central_lead_id,
                value: $destination->send_values ? $this->value($lead, $stage) : null,
                currency: TenantContext::currency(),
                email: is_string($contact->email) && $contact->email !== '' ? $contact->email : null,
                mobile: PhoneNumber::normalise($contact->mobile),
                clickIds: $lead->clickIds(),
                metaLeadId: filled($lead->meta_lead_id) ? (string) $lead->meta_lead_id : null,
                leadSource: $lead->channel?->value,
            ),
        };
    }

    /**
     * The amount approved or disbursed, for the stages that have one.
     */
    private function value(Lead $lead, ConversionStage $stage): ?float
    {
        $amount = match ($stage) {
            ConversionStage::Approved => $lead->lmsState?->approved_amount,
            ConversionStage::Disbursed => $lead->lmsState?->disbursed_amount,
            default => null,
        };

        return is_numeric($amount) && (float) $amount > 0 ? round((float) $amount, 2) : null;
    }
}
