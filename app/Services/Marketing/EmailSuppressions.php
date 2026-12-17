<?php

namespace App\Services\Marketing;

use App\Enums\EmailFeedbackType;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\SuppressionReason;
use App\Models\EmailFeedbackEvent;
use App\Models\EmailSuppression;
use App\Models\MarketingMessage;
use App\Models\User;
use App\Services\Ads\AdSpendImportManager;
use App\Services\Audit\AuditLogger;
use App\Services\Imports\SpreadsheetReader;
use App\Support\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The organisation's email suppression list. A hard bounce or a spam
 * complaint suppresses the address at once, soft bounces once they repeat
 * (`fynnhub.marketing.soft_bounce_limit` within
 * `soft_bounce_window_days`), and members can add an address by hand.
 * Suppressed addresses get no marketing email; those that bounced or were
 * added by hand get no email at all. Reports come from the mail
 * provider's bounce and complaint exports (any provider), and later from
 * its webhook; each report is kept once. Only keyed hashes of addresses
 * are stored, with a masked form for reading.
 */
class EmailSuppressions
{
    public const string SourceImport = 'import';

    public const string SourceManual = 'manual';

    public function __construct(private BlindIndex $index, private AuditLogger $audit, private SpreadsheetReader $reader) {}

    /**
     * Whether a message of this purpose may not be emailed to the address.
     */
    public function blocks(?string $email, MessagePurpose $purpose): bool
    {
        $hash = $this->index->email($email);

        if ($hash === null) {
            return false;
        }

        $suppression = EmailSuppression::query()->active()->where('email_hash', $hash)->first();

        return $suppression !== null && ($purpose === MessagePurpose::Marketing || $suppression->reason->blocksServiceMessages());
    }

    /**
     * Keep a bounce or complaint for an address and suppress it when the
     * rules say so. A report already kept (same source and id) is ignored.
     *
     * @return EmailFeedbackEvent|null the event, or null for a report already kept
     */
    public function recordFeedback(string $email, EmailFeedbackType $type, string $source, string $externalId, CarbonImmutable $occurredAt, ?string $detail = null): ?EmailFeedbackEvent
    {
        if (! filter_var(Str::lower(trim($email)), FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => "\"{$email}\" is not an email address."]);
        }

        $hash = (string) $this->index->email($email);
        $externalId = mb_substr($externalId, 0, 191);

        if (EmailFeedbackEvent::query()->where('source', $source)->where('external_id', $externalId)->exists()) {
            return null;
        }

        try {
            return DB::transaction(function () use ($email, $hash, $type, $source, $externalId, $occurredAt, $detail): EmailFeedbackEvent {
                $message = $this->messageFor($hash, $occurredAt);
                $event = EmailFeedbackEvent::query()->create([
                    'email_hash' => $hash,
                    'type' => $type,
                    'source' => $source,
                    'external_id' => $externalId,
                    'detail' => filled($detail) ? mb_substr(trim((string) $detail), 0, 500) : null,
                    'occurred_at' => $occurredAt->utc(),
                    'marketing_message_id' => $message?->getKey(),
                ]);

                if ($message !== null && ($message->feedback === null || $message->feedback === EmailFeedbackType::SoftBounce)) {
                    $message->forceFill(['feedback' => $type, 'feedback_at' => $occurredAt->utc()])->save();
                }

                [$reason, $since] = match ($type) {
                    EmailFeedbackType::HardBounce => [SuppressionReason::HardBounce, $occurredAt],
                    EmailFeedbackType::Complaint => [SuppressionReason::Complaint, $occurredAt],
                    EmailFeedbackType::SoftBounce => [SuppressionReason::RepeatedSoftBounce, $this->repeatedSoftBounceAt($hash)],
                };

                if ($since !== null) {
                    $this->suppressHash($hash, $this->mask($email), $reason, $source, $event->detail, $since, null);
                }

                return $event;
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Stop emailing an address by hand.
     */
    public function suppress(string $email, ?string $note, User $actor): EmailSuppression
    {
        $email = Str::lower(trim($email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['email' => 'Enter an email address.']);
        }

        $hash = (string) $this->index->email($email);

        if (EmailSuppression::query()->active()->where('email_hash', $hash)->exists()) {
            throw ValidationException::withMessages(['email' => 'This address is already suppressed.']);
        }

        return DB::transaction(fn (): EmailSuppression => $this->suppressHash($hash, $this->mask($email), SuppressionReason::Manual, self::SourceManual, $note, CarbonImmutable::now(), $actor));
    }

    /**
     * Email an address again, saying why: the person asked to, or the
     * mailbox works again. Earlier bounces no longer count.
     */
    public function lift(EmailSuppression $suppression, ?string $note, User $actor): EmailSuppression
    {
        if (! $suppression->isActive()) {
            throw ValidationException::withMessages(['note' => 'This address is not suppressed any more.']);
        }

        if (blank($note)) {
            throw ValidationException::withMessages(['note' => $suppression->reason === SuppressionReason::Complaint
                ? 'Say how the person asked to get emails again: they marked one as spam.'
                : 'Say why this address can be emailed again.']);
        }

        $suppression->forceFill(['lifted_at' => now(), 'lifted_by_user_id' => $actor->getKey(), 'lift_note' => mb_substr(trim((string) $note), 0, 500)])->save();
        $this->audit->log('email_suppression.lifted', "Emails to {$suppression->masked_email} allowed again", $suppression, ['reason' => $suppression->reason->value], $actor);

        return $suppression;
    }

    /**
     * Read a bounce and complaint export from the mail provider: a column
     * with the address ("Email", "Recipient", "Address"), one with the kind
     * ("Type", "Event", "Bounce type": hard or soft bounce, complaint or
     * spam), and optionally the time ("Date", "Timestamp", "Created") and
     * the reason ("Reason", "Description", "Diagnostic").
     *
     * @return array{read: int, recorded: int, already_kept: int, suppressed: int, failed: int, errors: list<array{row: int, message: string}>}
     */
    public function import(string $absolutePath, string $originalName, User $actor): array
    {
        $format = SpreadsheetReader::formatFor($originalName) ?? throw ValidationException::withMessages(['file' => 'Upload a CSV or Excel (.xlsx) file.']);

        try {
            $headers = $this->reader->headers($absolutePath, $format);
        } catch (Throwable $exception) {
            throw ValidationException::withMessages(['file' => 'The file could not be read: '.Str::limit($exception->getMessage(), 200)]);
        }

        $map = $this->columns($headers);

        if (! isset($map['email'], $map['type'])) {
            throw ValidationException::withMessages(['file' => 'The file needs an address column ("Email" or "Recipient") and a kind column ("Type" or "Event").']);
        }

        $limit = (int) config('fynnhub.marketing.suppression_import_max_rows');

        if (iterator_count($this->reader->rows($absolutePath, $format, $headers)) > $limit) {
            throw ValidationException::withMessages(['file' => "The file has more than {$limit} rows. Split it into smaller files."]);
        }

        $before = EmailSuppression::query()->active()->count();
        $result = ['read' => 0, 'recorded' => 0, 'already_kept' => 0, 'suppressed' => 0, 'failed' => 0, 'errors' => []];

        foreach ($this->reader->rows($absolutePath, $format, $headers) as $number => $row) {
            $result['read']++;

            $value = fn (string $field): string => isset($map[$field]) ? trim((string) ($row[$map[$field]] ?? '')) : '';
            $email = Str::lower($value('email'));
            $type = EmailFeedbackType::fromProviderName($value('type'));
            $at = $this->moment($value('date'));
            $problem = match (true) {
                ! filter_var($email, FILTER_VALIDATE_EMAIL) => "\"{$value('email')}\" is not an email address.",
                $type === null => "\"{$value('type')}\" is not a bounce or a complaint.",
                $at === null => "\"{$value('date')}\" is not a date.",
                $at->isFuture() => "{$at->toDateString()} is in the future.",
                default => null,
            };

            if ($problem !== null) {
                $result['failed']++;

                if (count($result['errors']) < 100) {
                    $result['errors'][] = ['row' => $number, 'message' => $problem];
                }

                continue;
            }

            $fingerprint = hash('sha256', implode('|', [$this->index->email($email), $type->value, $value('date'), $value('detail')]));
            $event = $this->recordFeedback($email, $type, self::SourceImport, $fingerprint, $at, $value('detail'));
            $event === null ? $result['already_kept']++ : $result['recorded']++;
        }

        $result['suppressed'] = EmailSuppression::query()->active()->count() - $before;
        $this->audit->log('email_suppression.imported', "Bounce and complaint file \"{$originalName}\" read: {$result['recorded']} reports, {$result['suppressed']} addresses suppressed", null, ['file' => $originalName, ...collect($result)->except('errors')->all()], $actor);

        return $result;
    }

    private function suppressHash(string $hash, ?string $masked, SuppressionReason $reason, string $source, ?string $detail, CarbonImmutable $at, ?User $actor): EmailSuppression
    {
        $suppression = EmailSuppression::query()->where('email_hash', $hash)->lockForUpdate()->first();

        if ($suppression?->isActive() === true) {
            if ($reason->blocksServiceMessages() && ! $suppression->reason->blocksServiceMessages()) {
                $suppression->forceFill(['reason' => $reason, 'source' => $source, 'detail' => filled($detail) ? mb_substr(trim((string) $detail), 0, 500) : null])->save();
                $this->audit->log('email_suppression.widened', "All emails to {$suppression->masked_email} stopped: {$reason->getLabel()}", $suppression, ['reason' => $reason->value, 'source' => $source], $actor);
            }

            return $suppression;
        }

        $attributes = [
            'masked_email' => $masked,
            'reason' => $reason,
            'source' => $source,
            'detail' => filled($detail) ? mb_substr(trim((string) $detail), 0, 500) : null,
            'created_by_user_id' => $actor?->getKey(),
            'suppressed_at' => $at->utc(),
            'lifted_at' => null,
            'lifted_by_user_id' => null,
            'lift_note' => null,
        ];

        $suppression === null
            ? $suppression = EmailSuppression::query()->create(['email_hash' => $hash, ...$attributes])
            : $suppression->forceFill($attributes)->save();

        $this->audit->log('email_suppression.added', "Emails to {$masked} stopped: {$reason->getLabel()}", $suppression, ['reason' => $reason->value, 'source' => $source], $actor);

        return $suppression;
    }

    /**
     * When the address reached `soft_bounce_limit` soft bounces within
     * `soft_bounce_window_days`, counting only bounces since it was last
     * allowed again, whatever order the reports arrived in (exports often
     * list the newest first); null while it has not.
     */
    private function repeatedSoftBounceAt(string $hash): ?CarbonImmutable
    {
        $limit = max(1, (int) config('fynnhub.marketing.soft_bounce_limit'));
        $window = (int) config('fynnhub.marketing.soft_bounce_window_days');
        $lifted = EmailSuppression::query()->where('email_hash', $hash)->value('lifted_at');
        $times = EmailFeedbackEvent::query()
            ->where('email_hash', $hash)
            ->where('type', EmailFeedbackType::SoftBounce)
            ->when($lifted !== null, fn (Builder $query) => $query->where('occurred_at', '>', $lifted))
            ->orderBy('occurred_at')
            ->pluck('occurred_at')
            ->map(fn (mixed $at): CarbonImmutable => CarbonImmutable::parse($at))
            ->values();

        for ($first = 0; $first + $limit <= $times->count(); $first++) {
            $last = $times[$first + $limit - 1];

            if ($times[$first]->gt($last->subDays($window))) {
                return $last;
            }
        }

        return null;
    }

    /**
     * The newest email sent to the address up to the report.
     */
    private function messageFor(string $hash, CarbonImmutable $at): ?MarketingMessage
    {
        return MarketingMessage::query()
            ->withoutGlobalScopes()
            ->where('organization_id', TenantContext::id())
            ->where('channel', MessageChannel::Email)
            ->where('status', MarketingMessageStatus::Sent)
            ->where('sent_at', '<=', $at->utc())
            ->whereHas('contact', fn ($query) => $query->where('email_hash', $hash))
            ->latest('sent_at')
            ->latest('id')
            ->first();
    }

    /**
     * "priya@example.com" is shown as "p***@example.com".
     */
    private function mask(string $email): string
    {
        [$local, $domain] = explode('@', Str::lower(trim($email)), 2) + [1 => ''];

        return Str::substr($local, 0, 1).'***@'.$domain;
    }

    /**
     * When a report happened: a timestamp with its time ("2026-12-10
     * 08:15:00", ISO 8601 with an offset, Unix seconds), or a date alone;
     * blank means now.
     */
    private function moment(string $value): ?CarbonImmutable
    {
        try {
            return match (true) {
                $value === '' => CarbonImmutable::now(),
                preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value) === 1 => CarbonImmutable::parse($value, 'UTC'),
                preg_match('/^\d{10}$/', $value) === 1 => CarbonImmutable::createFromTimestampUTC((int) $value),
                default => AdSpendImportManager::parseDate($value),
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The header holding each field.
     *
     * @param  list<string>  $headers
     * @return array<string, string>
     */
    private function columns(array $headers): array
    {
        $names = [
            'email' => ['email', 'email address', 'recipient', 'address', 'to', 'e-mail'],
            'type' => ['type', 'event', 'bounce type', 'kind', 'status', 'category'],
            'date' => ['date', 'timestamp', 'time', 'created', 'created at', 'occurred at'],
            'detail' => ['reason', 'description', 'diagnostic', 'diagnostic code', 'details', 'message'],
        ];
        $map = [];

        foreach ($headers as $header) {
            $name = Str::lower(trim($header));

            foreach ($names as $field => $aliases) {
                if (! isset($map[$field]) && in_array($name, $aliases, true)) {
                    $map[$field] = $header;
                }
            }
        }

        return $map;
    }
}
