<?php

namespace App\Services\Marketing\WhatsApp;

use App\Enums\AlertSeverity;
use App\Enums\ConsentChannel;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\Integration;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Models\Contact;
use App\Models\MarketingMessage;
use App\Models\WhatsAppNumber;
use App\Services\Consent\ConsentLedger;
use App\Services\Intake\InboundRecorder;
use App\Services\Monitoring\AlertManager;
use App\Support\BlindIndex;
use App\Support\PhoneNumber;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What Meta's WhatsApp webhook reports, applied to the client the phone
 * number belongs to:
 *
 * - delivery reports (sent, delivered, read, failed) on the messages FLI
 *   sent, each applied once: a time already recorded is kept, so a report
 *   delivered twice changes nothing, and "read" also counts as delivered;
 * - replies, kept once per WhatsApp message ID with their type only (never
 *   their text) and linked to the message replied to; a reply that is a
 *   stop word withdraws the person's WhatsApp marketing consent;
 * - the person's own choice in WhatsApp to stop or resume marketing
 *   messages: stopping withdraws consent, resuming is recorded but does not
 *   restore it.
 */
class WhatsAppEvents
{
    /**
     * Error code of a failed delivery when the person stopped marketing
     * messages from businesses.
     */
    private const int StoppedMarketing = 131050;

    public function __construct(
        private InboundRecorder $inbox,
        private ConsentLedger $consent,
        private BlindIndex $index,
        private AlertManager $alerts,
    ) {}

    /**
     * How many reports, replies and preferences the notification holds,
     * without anything that identifies a person.
     *
     * @param  array<string, mixed>  $payload
     * @return array{object: string, statuses: int, replies: int, preferences: int}
     */
    public static function summary(array $payload): array
    {
        $summary = ['object' => Str::limit((string) ($payload['object'] ?? 'unknown'), 60, ''), 'statuses' => 0, 'replies' => 0, 'preferences' => 0];

        foreach (self::changes($payload) as [, $field, $value]) {
            $summary['statuses'] += $field === 'messages' ? count((array) ($value['statuses'] ?? [])) : 0;
            $summary['replies'] += $field === 'messages' ? count((array) ($value['messages'] ?? [])) : 0;
            $summary['preferences'] += $field === 'user_preferences' ? count((array) ($value['user_preferences'] ?? [])) : 0;
        }

        return $summary;
    }

    /**
     * Apply a notification.
     *
     * @param  array<string, mixed>  $payload
     * @return array{applied: int, duplicates: int, opt_outs: int, ignored: int}
     */
    public function handle(array $payload, ?Request $request = null): array
    {
        $counts = ['applied' => 0, 'duplicates' => 0, 'opt_outs' => 0, 'ignored' => 0];

        if (($payload['object'] ?? null) !== 'whatsapp_business_account') {
            return $counts;
        }

        foreach (self::changes($payload) as [$entry, $field, $value]) {
            $number = $this->number($value, $entry);

            if ($number === null) {
                $counts['ignored']++;

                continue;
            }

            $outcome = TenantContext::run($number->organization_id, fn (): array => match ($field) {
                'messages' => $this->messages($number, $value, $request),
                'user_preferences' => $this->preferences($number, $value, $request),
                default => ['ignored' => 1],
            });

            foreach ($outcome as $key => $count) {
                $counts[$key] += $count;
            }
        }

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<string, int>
     */
    private function messages(WhatsAppNumber $number, array $value, ?Request $request): array
    {
        $counts = ['applied' => 0, 'duplicates' => 0, 'opt_outs' => 0, 'ignored' => 0];

        foreach ((array) ($value['statuses'] ?? []) as $status) {
            $counts[$this->status($number, (array) $status) ? 'applied' : 'ignored']++;
        }

        foreach ((array) ($value['messages'] ?? []) as $incoming) {
            $outcome = $this->reply($number, (array) $incoming, $request);
            $counts[$outcome === 'opt_out' ? 'applied' : $outcome]++;
            $counts['opt_outs'] += $outcome === 'opt_out' ? 1 : 0;
        }

        return $counts;
    }

    /**
     * A delivery report on a message FLI sent; false when it names no such
     * message or reports nothing FLI keeps.
     *
     * @param  array<string, mixed>  $status
     */
    private function status(WhatsAppNumber $number, array $status): bool
    {
        $message = $this->sentMessage($number, (string) ($status['id'] ?? ''));

        if ($message === null) {
            return false;
        }

        $at = $this->time($status['timestamp'] ?? null);
        $query = fn () => MarketingMessage::query()->whereKey($message->getKey());

        switch ($status['status'] ?? null) {
            case 'sent':
                return true;
            case 'delivered':
                $query()->whereNull('delivered_at')->update(['delivered_at' => $at]);

                return true;
            case 'read':
                $query()->whereNull('delivered_at')->update(['delivered_at' => $at]);
                $query()->whereNull('read_at')->update(['read_at' => $at]);

                return true;
            case 'failed':
                $error = (array) ($status['errors'][0] ?? []);
                $code = is_numeric($error['code'] ?? null) ? (int) $error['code'] : null;
                $reason = $error['error_data']['details'] ?? $error['message'] ?? $error['title'] ?? 'no reason given';

                $query()->where('status', MarketingMessageStatus::Sent)->whereNull('delivered_at')->update([
                    'status' => MarketingMessageStatus::Failed,
                    'error' => Str::limit('WhatsApp could not deliver it'.($code !== null ? " ({$code})" : '').': '.$reason, 500, ''),
                ]);

                if ($code === self::StoppedMarketing && $message->contact !== null) {
                    $this->consent->recordChannelOptOut($message->contact, $message->lead_id, ConsentChannel::WhatsApp, 'WhatsApp reported that the person stopped marketing messages', ['marketing_message_id' => $message->getKey()], $at);
                }

                return true;
            default:
                return false;
        }
    }

    /**
     * A message from the person: 'applied', 'opt_out', 'duplicates' (kept
     * already) or 'ignored' (no message ID).
     *
     * @param  array<string, mixed>  $incoming
     */
    private function reply(WhatsAppNumber $number, array $incoming, ?Request $request): string
    {
        $id = (string) ($incoming['id'] ?? '');

        if ($id === '') {
            return 'ignored';
        }

        $type = Str::limit((string) ($incoming['type'] ?? 'unknown'), 30, '');
        $text = match ($type) {
            'text' => (string) ($incoming['text']['body'] ?? ''),
            'button' => (string) ($incoming['button']['text'] ?? $incoming['button']['payload'] ?? ''),
            'interactive' => (string) ($incoming['interactive']['button_reply']['title'] ?? ''),
            default => '',
        };
        $stops = $this->isStopWord($text);
        $contact = $this->contact((string) ($incoming['from'] ?? ''));
        $repliedTo = $this->sentMessage($number, (string) ($incoming['context']['id'] ?? ''))
            ?? ($contact === null ? null : MarketingMessage::query()
                ->where('contact_id', $contact->getKey())
                ->where('workspace_id', $number->workspace_id)
                ->where('channel', MessageChannel::WhatsApp)
                ->whereNotNull('sent_at')
                ->where('sent_at', '>=', now()->subDays(30))
                ->latest('sent_at')
                ->first());
        $leadId = $repliedTo?->lead_id ?? $contact?->leads()->latest('id')->value('id');
        $at = $this->time($incoming['timestamp'] ?? null);

        return DB::transaction(function () use ($id, $type, $text, $stops, $contact, $repliedTo, $leadId, $at, $request): string {
            $row = $this->inbox->recordPayload(InboundChannel::WhatsAppReply, ['type' => $type, 'opt_out' => $stops, 'in_reply_to' => $repliedTo?->getKey()], $id, 'whatsapp.reply', request: $request);

            if (! $row->wasRecentlyCreated) {
                return 'duplicates';
            }

            if ($repliedTo !== null) {
                MarketingMessage::query()->whereKey($repliedTo->getKey())->whereNull('replied_at')->update(['replied_at' => $at]);
            }

            $optedOut = $stops && $contact !== null
                && $this->consent->recordChannelOptOut($contact, $leadId, ConsentChannel::WhatsApp, 'replied "'.Str::limit(trim($text), 40).'" on WhatsApp', array_filter(['marketing_message_id' => $repliedTo?->getKey()]), $at) !== null;

            $row->forceFill([
                'lead_id' => $leadId,
                'status' => InboundStatus::Processed,
                'status_reason' => match (true) {
                    $optedOut => 'Stop word: WhatsApp marketing consent withdrawn.',
                    $stops && $contact === null => 'Stop word from a number that matches no contact.',
                    $stops => 'Stop word: WhatsApp marketing consent was already withdrawn.',
                    $repliedTo !== null => 'Reply to a message FLI sent.',
                    default => 'Message that answers no message FLI sent in the last 30 days.',
                },
                'processed_at' => now(),
            ])->save();

            return $optedOut ? 'opt_out' : 'applied';
        });
    }

    /**
     * The person's choice in WhatsApp to stop or resume marketing messages.
     *
     * @param  array<string, mixed>  $value
     * @return array<string, int>
     */
    private function preferences(WhatsAppNumber $number, array $value, ?Request $request): array
    {
        $counts = ['applied' => 0, 'duplicates' => 0, 'opt_outs' => 0, 'ignored' => 0];

        foreach ((array) ($value['user_preferences'] ?? []) as $preference) {
            $preference = (array) $preference;
            $choice = $preference['value'] ?? null;

            if (($preference['category'] ?? null) !== 'marketing_messages' || ! in_array($choice, ['stop', 'resume'], true)) {
                $counts['ignored']++;

                continue;
            }

            $contact = $this->contact((string) ($preference['wa_id'] ?? ''));
            $at = $this->time($preference['timestamp'] ?? null);
            $externalId = 'preference:'.hash('sha256', implode('|', [$number->phone_number_id, $preference['wa_id'] ?? '', $choice, $preference['timestamp'] ?? '']));

            $outcome = DB::transaction(function () use ($externalId, $choice, $contact, $at, $request): string {
                $leadId = $contact?->leads()->latest('id')->value('id');
                $row = $this->inbox->recordPayload(InboundChannel::WhatsAppReply, ['type' => 'marketing_preference', 'value' => $choice], $externalId, 'whatsapp.preference_'.$choice, request: $request);

                if (! $row->wasRecentlyCreated) {
                    return 'duplicates';
                }

                $optedOut = $choice === 'stop' && $contact !== null
                    && $this->consent->recordChannelOptOut($contact, $leadId, ConsentChannel::WhatsApp, 'chose in WhatsApp to stop marketing messages', [], $at) !== null;

                $row->forceFill([
                    'lead_id' => $leadId,
                    'status' => InboundStatus::Processed,
                    'status_reason' => match (true) {
                        $contact === null => 'From a number that matches no contact.',
                        $choice === 'resume' => 'Chose to receive marketing messages again. Recorded only: marketing consent is not restored by this.',
                        $optedOut => 'WhatsApp marketing consent withdrawn.',
                        default => 'WhatsApp marketing consent was already withdrawn.',
                    },
                    'processed_at' => now(),
                ])->save();

                return $optedOut ? 'opt_out' : 'applied';
            });

            $counts[$outcome === 'opt_out' ? 'applied' : $outcome]++;
            $counts['opt_outs'] += $outcome === 'opt_out' ? 1 : 0;
        }

        return $counts;
    }

    /**
     * Each change of the notification with its entry.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{0: array<string, mixed>, 1: string, 2: array<string, mixed>}>
     */
    private static function changes(array $payload): array
    {
        $changes = [];

        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) (((array) $entry)['changes'] ?? []) as $change) {
                $changes[] = [(array) $entry, (string) (((array) $change)['field'] ?? ''), (array) (((array) $change)['value'] ?? [])];
            }
        }

        return $changes;
    }

    /**
     * The connected number a change is about: by its phone number ID, else
     * (for reports without one) by the business account. An unknown number
     * raises a platform alert.
     *
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $entry
     */
    private function number(array $value, array $entry): ?WhatsAppNumber
    {
        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        $number = TenantContext::run(null, fn (): ?WhatsAppNumber => $phoneNumberId !== ''
            ? WhatsAppNumber::query()->where('phone_number_id', $phoneNumberId)->first()
            : WhatsAppNumber::query()->where('business_account_id', (string) ($entry['id'] ?? ''))->where('business_account_id', '!=', '')->oldest('id')->first());

        if ($number === null) {
            TenantContext::run(null, fn () => $this->alerts->raise('whatsapp.number_not_connected', AlertSeverity::Warning, 'WhatsApp sent updates for a number no organization has connected', 'Phone number ID '.($phoneNumberId !== '' ? $phoneNumberId : '?').', business account '.($entry['id'] ?? '?').'.', Integration::Meta));
        }

        return $number;
    }

    /**
     * The message FLI sent from this number with the provider's message ID.
     */
    private function sentMessage(WhatsAppNumber $number, string $providerMessageId): ?MarketingMessage
    {
        if ($providerMessageId === '') {
            return null;
        }

        return MarketingMessage::query()
            ->where('provider', MessageChannel::WhatsApp->value)
            ->where('provider_message_id', $providerMessageId)
            ->where('workspace_id', $number->workspace_id)
            ->first();
    }

    /**
     * The contact with this WhatsApp number (Indian mobiles only).
     */
    private function contact(string $waId): ?Contact
    {
        $mobile = PhoneNumber::normalise($waId);

        return $mobile === null ? null : Contact::query()->where('mobile_hash', $this->index->mobile($mobile))->first();
    }

    private function isStopWord(string $text): bool
    {
        $text = trim(mb_strtolower(preg_replace('/\s+/u', ' ', $text) ?? ''), " \t\n\r\0\x0B.!");

        return $text !== '' && in_array($text, array_map(mb_strtolower(...), (array) config('fynnhub.whatsapp.stop_words')), true);
    }

    /**
     * When Meta says it happened (Unix seconds), not later than now.
     */
    private function time(mixed $timestamp): CarbonImmutable
    {
        $now = CarbonImmutable::now();

        if (! is_numeric($timestamp)) {
            return $now;
        }

        $at = CarbonImmutable::createFromTimestampUTC((int) $timestamp);

        return $at->greaterThan($now) ? $now : $at;
    }
}
