<?php

namespace App\Services\Conversions;

use App\Enums\ConsentPurpose;
use App\Enums\ConversionPlatform;
use App\Enums\ConversionStage;
use App\Enums\DeliveryStatus;
use App\Models\ConversionDestination;
use App\Models\Lead;
use App\Models\OutboundDelivery;
use App\Services\Consent\ConsentLedger;
use App\Services\Outbound\OutboundDispatcher;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Puts a lead's progress in the outbox for each of its client's active
 * conversion destinations, in the same transaction as the change. Only a
 * person whose latest answer about sharing with ad platforms is yes is
 * queued at all; GA4 receives only leads that came with the visitor's
 * Google Analytics client ID. Each stage goes to a destination once: the
 * outbox key is the destination, the lead and the stage, so a repeated or
 * replayed change never sends it twice. Reaching a sales stage also
 * queues the earlier sales stages not sent yet.
 */
class ConversionQueue
{
    public function __construct(
        private ConsentLedger $consents,
        private OutboundDispatcher $dispatcher,
    ) {}

    /**
     * @return int how many conversions were queued
     */
    public function queue(Lead $lead, ConversionStage $stage, CarbonInterface $occurredAt): int
    {
        if ($lead->contact_id === null || $lead->isErased()) {
            return 0;
        }

        $destinations = ConversionDestination::query()
            ->where('workspace_id', $lead->workspace_id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        if ($destinations->isEmpty() || ! $this->consents->grants($lead->contact_id, ConsentPurpose::AdMeasurement)) {
            return 0;
        }

        $clickIds = $lead->clickIds();
        $queued = 0;

        foreach ($destinations as $destination) {
            if ($destination->platform === ConversionPlatform::Ga4 && ! isset($clickIds['ga_client_id'])) {
                continue;
            }

            foreach ($stage->withEarlierStages() as $reached) {
                if ($destination->eventFor($reached) !== null) {
                    $queued += (int) $this->put($destination, $lead, $reached, $occurredAt);
                }
            }
        }

        return $queued;
    }

    private function put(ConversionDestination $destination, Lead $lead, ConversionStage $stage, CarbonInterface $occurredAt): bool
    {
        $delivery = OutboundDelivery::query()->firstOrCreate(
            ['idempotency_key' => $destination->deliveryKeyPrefix().$lead->getKey().':'.$stage->value],
            [
                'target' => $destination->platform->target(),
                'lead_id' => $lead->getKey(),
                'event' => 'conversion.'.$stage->value,
                'payload' => [
                    'destination_id' => $destination->getKey(),
                    'stage' => $stage->value,
                    'occurred_at' => $occurredAt->toIso8601String(),
                ],
                'status' => DeliveryStatus::Pending,
            ],
        );

        if ($delivery->wasRecentlyCreated) {
            DB::afterCommit(fn () => $this->dispatcher->dispatch($delivery));
        }

        return $delivery->wasRecentlyCreated;
    }
}
