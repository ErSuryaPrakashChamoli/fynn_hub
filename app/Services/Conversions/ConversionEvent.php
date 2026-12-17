<?php

namespace App\Services\Conversions;

use App\Enums\ConversionStage;
use App\Models\ConversionDestination;
use Carbon\CarbonImmutable;

/**
 * One stage of one lead, ready to be reported to a destination: what the
 * platform receives is built from this, at the moment of sending.
 */
final readonly class ConversionEvent
{
    /**
     * @param  string  $eventId  the same on every attempt, so the platform can drop a repeat
     * @param  string|null  $mobile  10-digit Indian mobile
     * @param  array<string, string>  $clickIds  see App\Support\ClickIdentifiers
     * @param  string  $leadKey  FLI's lead ID, sent only hashed
     * @param  string|null  $leadSource  the channel the lead came through, such as website or google_ads
     */
    public function __construct(
        public ConversionDestination $destination,
        public ConversionStage $stage,
        public string $eventName,
        public string $eventId,
        public CarbonImmutable $occurredAt,
        public CarbonImmutable $leadReceivedAt,
        public string $leadKey,
        public ?float $value = null,
        public string $currency = 'INR',
        public ?string $email = null,
        public ?string $mobile = null,
        public array $clickIds = [],
        public ?string $metaLeadId = null,
        public ?string $leadSource = null,
    ) {}
}
