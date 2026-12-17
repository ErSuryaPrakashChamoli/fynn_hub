<?php

namespace App\Services\Conversions;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Services\Meta\MetaGraphClient;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Support\Str;

/**
 * Reports a stage to a Meta dataset through the Conversions API, as a
 * system-generated event with hashed contact details. A lead from a Meta
 * lead form also carries its Meta lead ID and is marked as coming from a
 * CRM, which Meta's conversion leads optimisation uses. The event ID is
 * the same on every attempt, so Meta drops a repeat.
 *
 * An invalid token (190) raises an alert and is not retried; temporary
 * errors, throttling and server errors are retried; any other refusal is
 * final.
 */
class MetaConversionsSender implements ConversionSender
{
    /**
     * Graph error codes worth trying again later.
     *
     * @var list<int>
     */
    private const array TemporaryCodes = [1, 2, 4, 17, 32, 341, 613];

    public function __construct(private MetaGraphClient $graph, private AlertManager $alerts) {}

    public function send(ConversionEvent $event, ?string $testEventCode = null): ConversionAnswer
    {
        $destination = $event->destination;
        $response = $this->graph->sendConversionEvents($destination->account_id, [self::event($event)], (string) $destination->secret, $testEventCode);
        $code = MetaGraphClient::errorCode($response);

        if ($response->successful()) {
            $received = $response->get('events_received');
            $trace = $response->get('fbtrace_id');

            return is_numeric($received) && (int) $received < 1
                ? ConversionAnswer::failed($response, 'Meta answered without recording the event.')
                : ConversionAnswer::delivered($response, is_string($trace) ? Str::limit($trace, 100, '') : null);
        }

        if ($code === 190 || $response->status === 401) {
            $this->alerts->raise(
                'conversions.token_invalid.'.$destination->getKey(),
                AlertSeverity::Critical,
                'Meta no longer accepts a Conversions API token',
                'Dataset '.$destination->account_id.' stopped receiving conversions: '.$response->error,
                Integration::Meta,
                ['conversion_destination' => $destination->getKey()],
            );

            return ConversionAnswer::failed($response, 'Meta no longer accepts the access token ('.($code ?? $response->status).'). Paste a new one under Marketing → Conversion destinations.');
        }

        $detail = $response->get('error.error_user_msg') ?? $response->get('error.message') ?? $response->error ?? 'no reason given';
        $error = 'Meta refused the event'.($code === null ? '' : ' ('.$code.')').': '.Str::limit((string) $detail, 300);

        if ($this->isTemporary($response, $code)) {
            return ConversionAnswer::retry($response, $response->status === null ? (string) $response->error : $error);
        }

        return ConversionAnswer::rejected($error, $response);
    }

    /**
     * The server event Meta receives.
     *
     * @return array<string, mixed>
     */
    public static function event(ConversionEvent $event): array
    {
        $clickIds = $event->clickIds;
        $fbc = $clickIds['fbc'] ?? (isset($clickIds['fbclid']) ? 'fb.1.'.$event->leadReceivedAt->getTimestampMs().'.'.$clickIds['fbclid'] : null);
        $fromLeadForm = $event->metaLeadId !== null && preg_match('/^\d{10,20}$/', $event->metaLeadId) === 1;

        $userData = array_filter([
            'em' => $event->email === null ? null : [HashedIdentity::metaEmail($event->email)],
            'ph' => $event->mobile === null ? null : [HashedIdentity::metaPhone($event->mobile)],
            'external_id' => [HashedIdentity::sha256($event->leadKey)],
            'country' => [HashedIdentity::sha256('in')],
            'fbc' => $fbc,
            'fbp' => $clickIds['fbp'] ?? null,
            'lead_id' => $fromLeadForm ? (int) $event->metaLeadId : null,
        ], fn (mixed $value): bool => $value !== null);

        $customData = array_filter([
            'event_source' => $fromLeadForm ? 'crm' : null,
            'lead_event_source' => $fromLeadForm ? (string) config('fynnhub.conversions.lead_event_source') : null,
            'value' => $event->value,
            'currency' => $event->value === null ? null : $event->currency,
        ], fn (mixed $value): bool => $value !== null);

        return array_filter([
            'event_name' => $event->eventName,
            'event_time' => min($event->occurredAt->getTimestamp(), now()->getTimestamp()),
            'event_id' => $event->eventId,
            'action_source' => 'system_generated',
            'user_data' => $userData,
            'custom_data' => $customData === [] ? null : $customData,
        ], fn (mixed $value): bool => $value !== null);
    }

    private function isTemporary(RemoteResponse $response, ?int $code): bool
    {
        return $response->status === null
            || $response->status === 429
            || $response->status >= 500
            || in_array($code, self::TemporaryCodes, true)
            || $response->get('error.is_transient') === true;
    }
}
