<?php

namespace App\Services\Intake;

use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Http\Responses\IntakeResponse;
use App\Jobs\FetchMetaLead;
use App\Jobs\ProcessLmsEvent;
use App\Jobs\ProcessPaymentEvent;
use App\Models\InboundMessage;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Intake\Adapters\GoogleAdsLeadAdapter;
use App\Services\Intake\Adapters\PartnerApiAdapter;
use App\Services\Intake\Adapters\WebsiteFynnOnAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Processes a recorded inbound message again, for example after an outage
 * or a configuration fix. Replays are safe: intake deduplicates by source,
 * external ID and event, LMS events by sequence, and a payment is settled
 * once.
 */
class InboundReplayer
{
    /**
     * Messages stuck in these states for this long are treated as crashed.
     */
    public const int StuckAfterMinutes = 15;

    public function __construct(
        private InboundRecorder $inbox,
        private LeadIntake $intake,
        private WebsiteFynnOnAdapter $website,
        private PartnerApiAdapter $partner,
        private GoogleAdsLeadAdapter $googleAds,
        private AuditLogger $audit,
    ) {}

    public function canReplay(InboundMessage $message): bool
    {
        if ($message->body_pruned_at !== null || blank($message->getRawOriginal('body'))) {
            return false;
        }

        if (! in_array($message->channel, [InboundChannel::Website, InboundChannel::Partner, InboundChannel::LmsEvent, InboundChannel::MetaLead, InboundChannel::GoogleAdsLead, InboundChannel::PaymentWebhook], true)) {
            return false;
        }

        // A Google Ads test lead never becomes a lead.
        if ($message->channel === InboundChannel::GoogleAdsLead && $message->external_id === null) {
            return false;
        }

        return match ($message->status) {
            InboundStatus::Failed, InboundStatus::Held => true,
            // A Meta lead is rejected when its Page or form is not set up; it can succeed once it is.
            InboundStatus::Rejected => $message->channel === InboundChannel::MetaLead,
            InboundStatus::Received, InboundStatus::Processing => $message->updated_at?->lt(now()->subMinutes(self::StuckAfterMinutes)) === true,
            default => false,
        };
    }

    public function replay(InboundMessage $message, User $user): void
    {
        if (! $this->canReplay($message)) {
            throw new LogicException("Inbound message {$message->uuid} cannot be replayed in status {$message->status->value}.");
        }

        $this->audit->log('inbound.replayed', "Replayed inbound {$message->channel->getLabel()} message {$message->uuid}", $message, ['previous_status' => $message->status->value], $user);

        match ($message->channel) {
            InboundChannel::Website, InboundChannel::Partner, InboundChannel::GoogleAdsLead => $this->replayIntake($message),
            InboundChannel::LmsEvent => ProcessLmsEvent::dispatch($message->getKey(), acceptGap: true),
            InboundChannel::MetaLead => FetchMetaLead::dispatch($message->getKey()),
            InboundChannel::PaymentWebhook => ProcessPaymentEvent::dispatch($message->getKey()),
            default => null,
        };
    }

    private function replayIntake(InboundMessage $message): void
    {
        $source = $message->source ?? LeadSource::findByCode(LeadSource::Website);

        $this->inbox->complete($message, function (InboundMessage $message) use ($source): JsonResponse {
            if ($source === null || ! $source->is_active) {
                return IntakeResponse::sourcePaused();
            }

            $payload = $message->decodedBody();

            if ($payload === null) {
                throw ValidationException::withMessages(['body' => 'The recorded body is not a JSON object.']);
            }

            $incoming = match ($message->channel) {
                InboundChannel::Partner => $this->partner->toIncomingLead($payload, $source),
                InboundChannel::GoogleAdsLead => $this->googleAds->toIncomingLead($payload, $source),
                default => $this->website->toIncomingLead($payload, $source),
            };

            return IntakeResponse::make($this->intake->ingest($incoming, $message));
        });
    }
}
