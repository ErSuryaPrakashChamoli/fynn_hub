<?php

namespace App\Services\Consent;

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\LeadSubmission;
use App\Models\MarketingMessage;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Each person's consent history. Records are only ever added; the latest
 * record for a purpose (on the channel asked about, or on all channels)
 * is the person's current answer.
 */
class ConsentLedger
{
    public function __construct(private AuditLogger $audit) {}

    /**
     * Write the statements that arrived with a submission.
     *
     * @param  list<ConsentStatement>  $statements
     */
    public function recordStatements(Lead $lead, LeadSubmission $submission, array $statements): void
    {
        foreach ($statements as $statement) {
            ConsentRecord::query()->create([
                'contact_id' => $lead->contact_id,
                'lead_id' => $lead->getKey(),
                'lead_submission_id' => $submission->getKey(),
                'purpose' => $statement->purpose,
                'channel' => $statement->channel,
                'status' => $statement->status,
                'source' => $statement->source,
                'wording' => $statement->wording === null ? null : Str::limit($statement->wording, 2000, ''),
                'evidence' => $statement->evidence === [] ? null : $statement->evidence,
                'captured_at' => $statement->capturedAt === null || $statement->capturedAt->isFuture() ? now() : $statement->capturedAt->setTimezone((string) config('app.timezone')),
                'recorded_by_user_id' => $statement->recordedByUserId,
            ]);
        }
    }

    /**
     * A team member records what the customer said (for example, a request
     * to stop calls). The note is kept as evidence and the entry audited.
     */
    public function recordByOperator(Lead $lead, ConsentPurpose $purpose, ConsentChannel $channel, ConsentStatus $status, string $note, User $user): ConsentRecord
    {
        $record = ConsentRecord::query()->create([
            'contact_id' => $lead->contact_id,
            'lead_id' => $lead->getKey(),
            'purpose' => $purpose,
            'channel' => $channel,
            'status' => $status,
            'source' => ConsentSource::Operator,
            'evidence' => ['note' => Str::limit($note, 500, '')],
            'captured_at' => now(),
            'recorded_by_user_id' => $user->getKey(),
        ]);

        $this->audit->log(
            'consent.recorded',
            "Consent for {$purpose->getLabel()} ({$channel->getLabel()}) recorded as {$status->getLabel()} on lead {$lead->reference}",
            $lead,
            ['purpose' => $purpose->value, 'channel' => $channel->value, 'status' => $status->value],
            $user,
        );

        return $record;
    }

    /**
     * The person used the unsubscribe link of a marketing message: their
     * marketing consent on that channel is withdrawn. Repeated clicks add
     * nothing.
     */
    public function recordUnsubscribe(MarketingMessage $message): ?ConsentRecord
    {
        $channel = $message->channel->consentChannel();
        $current = $this->current($message->contact_id, ConsentPurpose::Marketing, $channel);

        if ($current !== null && ! $current->status->allows()) {
            return null;
        }

        $record = ConsentRecord::query()->create([
            'contact_id' => $message->contact_id,
            'lead_id' => $message->lead_id,
            'purpose' => ConsentPurpose::Marketing,
            'channel' => $channel,
            'status' => ConsentStatus::Withdrawn,
            'source' => ConsentSource::Unsubscribe,
            'evidence' => array_filter(['marketing_message_id' => $message->getKey(), 'campaign_id' => $message->campaign_id]),
            'captured_at' => now(),
        ]);

        $this->audit->log('consent.unsubscribed', 'Unsubscribed from '.$message->channel->getLabel().' marketing through a message link', $record, ['marketing_message_id' => $message->getKey()]);

        return $record;
    }

    /**
     * The person stopped marketing on the channel itself, for example by
     * replying STOP on WhatsApp or using WhatsApp's own "stop promotions"
     * button: their marketing consent on that channel is withdrawn. Nothing
     * is added when it already is.
     *
     * @param  array<string, int|string>  $evidence  what showed it, such as the message replied to
     */
    public function recordChannelOptOut(Contact $contact, ?int $leadId, ConsentChannel $channel, string $how, array $evidence, ?CarbonInterface $at = null): ?ConsentRecord
    {
        if ($this->refuses($contact, ConsentPurpose::Marketing, $channel)) {
            return null;
        }

        $record = ConsentRecord::query()->create([
            'contact_id' => $contact->getKey(),
            'lead_id' => $leadId,
            'purpose' => ConsentPurpose::Marketing,
            'channel' => $channel,
            'status' => ConsentStatus::Withdrawn,
            'source' => ConsentSource::ChannelOptOut,
            'wording' => Str::limit($how, 500, ''),
            'evidence' => $evidence === [] ? null : $evidence,
            'captured_at' => $at ?? now(),
        ]);

        $this->audit->log('consent.opted_out', 'Opted out of '.$channel->getLabel().' marketing: '.$how, $record, $evidence);

        return $record;
    }

    /**
     * The person's current answer for a purpose on a channel: the latest
     * record for that channel or for all channels.
     */
    public function current(Contact|int $contact, ConsentPurpose $purpose, ConsentChannel $channel = ConsentChannel::Any): ?ConsentRecord
    {
        return ConsentRecord::query()
            ->where('contact_id', $contact instanceof Contact ? $contact->getKey() : $contact)
            ->where('purpose', $purpose)
            ->whereIn('channel', array_values(array_unique([ConsentChannel::Any->value, $channel->value])))
            ->orderByDesc('captured_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Whether the person's current answer is yes. No record at all is not.
     */
    public function grants(Contact|int $contact, ConsentPurpose $purpose, ConsentChannel $channel = ConsentChannel::Any): bool
    {
        return $this->current($contact, $purpose, $channel)?->status->allows() === true;
    }

    /**
     * Whether the person's current answer is a refusal or a withdrawal. No
     * record at all is not a refusal.
     */
    public function refuses(Contact|int $contact, ConsentPurpose $purpose, ConsentChannel $channel = ConsentChannel::Any): bool
    {
        $current = $this->current($contact, $purpose, $channel);

        return $current !== null && ! $current->status->allows();
    }
}
