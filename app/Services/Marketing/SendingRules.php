<?php

namespace App\Services\Marketing;

use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\SkipReason;
use App\Models\Contact;
use App\Models\MarketingMessage;
use App\Services\Consent\ConsentLedger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Whether a person may be sent a message now, checked again right before
 * each send (a person may unsubscribe while a campaign runs):
 *
 * - an address for the channel;
 * - email: the address is not on the suppression list (bounced, marked
 *   as spam, or added by a member; spam complaints stop marketing only);
 * - marketing: their latest marketing answer on that channel (or all
 *   channels) is a "yes"; no answer is not a yes;
 * - service: they have not refused contact about their enquiry;
 * - marketing: fewer than `weekly_cap` marketing messages on the channel
 *   in the last 7 days;
 * - SMS and WhatsApp: only in the daytime, in the organization's timezone.
 */
class SendingRules
{
    public function __construct(private ConsentLedger $consents, private EmailSuppressions $suppressions) {}

    public function address(Contact $contact, MessageChannel $channel): ?string
    {
        $address = $channel === MessageChannel::Email ? $contact->email : $contact->mobile;

        return filled($address) ? (string) $address : null;
    }

    public function skipReason(Contact $contact, MessageChannel $channel, MessagePurpose $purpose, ?int $exceptMessageId = null): ?SkipReason
    {
        if ($this->address($contact, $channel) === null) {
            return SkipReason::NoAddress;
        }

        if ($channel === MessageChannel::Email && $this->suppressions->blocks($contact->email, $purpose)) {
            return SkipReason::Suppressed;
        }

        $answer = $this->consents->current($contact, $purpose->consentPurpose(), $channel->consentChannel());

        if ($answer !== null && ! $answer->status->allows()) {
            return SkipReason::Refused;
        }

        if ($purpose === MessagePurpose::Marketing && $answer === null) {
            return SkipReason::NoConsent;
        }

        if ($purpose === MessagePurpose::Marketing && $this->sentThisWeek($contact, $channel, $exceptMessageId) >= (int) config('fynnhub.marketing.weekly_cap')) {
            return SkipReason::FrequencyCap;
        }

        return null;
    }

    /**
     * The earliest moment the channel may send, from now: SMS and WhatsApp
     * wait for the morning outside the allowed hours.
     */
    public function earliestSend(MessageChannel $channel, ?CarbonImmutable $from = null): CarbonImmutable
    {
        $from ??= CarbonImmutable::now();

        if (! $channel->hasQuietHours()) {
            return $from;
        }

        $timezone = TenantContext::organization()?->timezone ?? (string) config('app.timezone');
        $local = $from->setTimezone($timezone);
        $start = (int) config('fynnhub.marketing.quiet_hours_end');
        $end = (int) config('fynnhub.marketing.quiet_hours_start');

        if ($local->hour >= $start && $local->hour < $end) {
            return $from;
        }

        $morning = $local->setTime($start, 0);

        return ($local->hour >= $end ? $morning->addDay() : $morning)->setTimezone((string) config('app.timezone'));
    }

    private function sentThisWeek(Contact $contact, MessageChannel $channel, ?int $exceptMessageId): int
    {
        return MarketingMessage::query()
            ->where('contact_id', $contact->getKey())
            ->where('channel', $channel)
            ->where('purpose', MessagePurpose::Marketing)
            ->where('status', MarketingMessageStatus::Sent)
            ->where('sent_at', '>=', now()->subDays(7)->utc())
            ->when($exceptMessageId !== null, fn ($query) => $query->whereKeyNot($exceptMessageId))
            ->count();
    }
}
