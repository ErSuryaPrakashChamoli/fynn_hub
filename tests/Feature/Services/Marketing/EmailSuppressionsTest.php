<?php

use App\Enums\EmailFeedbackType;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\SuppressionReason;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Contact;
use App\Models\EmailFeedbackEvent;
use App\Models\EmailSuppression;
use App\Models\MarketingMessage;
use App\Models\Organization;
use App\Models\User;
use App\Services\Marketing\EmailSuppressions;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-16 10:00:00');
    $this->suppressions = app(EmailSuppressions::class);
    $this->manager = User::factory()->role(UserRole::AccountManager)->create();
    Storage::fake('local');
});

/**
 * A marketing message on the channel to the person, sent at the time.
 */
function sentEmailTo(Contact $contact, string $at, MessageChannel $channel = MessageChannel::Email): MarketingMessage
{
    $campaign = Campaign::factory()->create();

    return MarketingMessage::query()->create([
        'workspace_id' => $campaign->workspace_id,
        'campaign_id' => $campaign->id,
        'contact_id' => $contact->id,
        'channel' => $channel,
        'purpose' => MessagePurpose::Marketing,
        'status' => MarketingMessageStatus::Sent,
        'sent_at' => $at,
    ]);
}

/**
 * A bounce and complaint export saved as a CSV file.
 *
 * @param  list<list<string>>  $rows
 */
function bounceFile(array $rows): string
{
    $handle = fopen('php://temp', 'w+');

    foreach ($rows as $row) {
        fputcsv($handle, $row, escape: '');
    }

    rewind($handle);
    $name = Str::random(10).'.csv';
    Storage::disk('local')->put($name, (string) stream_get_contents($handle));
    fclose($handle);

    return Storage::disk('local')->path($name);
}

it('suppresses a hard bounce at once, on the email that bounced', function () {
    $contact = Contact::factory()->withEmail('priya@example.com')->create();
    $older = sentEmailTo($contact, '2026-12-10 09:00:00');
    $bounced = sentEmailTo($contact, '2026-12-15 09:00:00');
    sentEmailTo($contact, '2026-12-15 10:00:00', MessageChannel::Sms);
    sentEmailTo($contact, '2026-12-16 09:30:00');
    sentEmailTo(Contact::factory()->create(), '2026-12-15 11:00:00');

    $event = $this->suppressions->recordFeedback('Priya@Example.com ', EmailFeedbackType::HardBounce, 'import', 'row-1', CarbonImmutable::parse('2026-12-15 11:30:00'), '550 5.1.1 user unknown');

    expect($event->marketing_message_id)->toBe($bounced->id)
        ->and($bounced->fresh())->feedback->toBe(EmailFeedbackType::HardBounce)->feedback_at->toDateTimeString()->toBe('2026-12-15 11:30:00')
        ->and($older->fresh()->feedback)->toBeNull()
        ->and(EmailSuppression::query()->sole())
        ->masked_email->toBe('p***@example.com')
        ->reason->toBe(SuppressionReason::HardBounce)
        ->source->toBe('import')
        ->detail->toBe('550 5.1.1 user unknown')
        ->suppressed_at->toDateTimeString()->toBe('2026-12-15 11:30:00')
        ->and($this->suppressions->blocks('priya@example.com', MessagePurpose::Marketing))->toBeTrue()
        ->and($this->suppressions->blocks('priya@example.com', MessagePurpose::Service))->toBeTrue()
        ->and($this->suppressions->blocks('ravi@example.com', MessagePurpose::Marketing))->toBeFalse()
        ->and($this->suppressions->blocks(null, MessagePurpose::Marketing))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'email_suppression.added')->sole()->description)->toBe('Emails to p***@example.com stopped: The address bounced');
});

it('stops only marketing to a person who marked an email as spam', function () {
    $this->suppressions->recordFeedback('asha@example.com', EmailFeedbackType::Complaint, 'import', 'c-1', CarbonImmutable::parse('2026-12-15 10:00:00'));

    expect($this->suppressions->blocks('asha@example.com', MessagePurpose::Marketing))->toBeTrue()
        ->and($this->suppressions->blocks('asha@example.com', MessagePurpose::Service))->toBeFalse();

    $this->suppressions->recordFeedback('asha@example.com', EmailFeedbackType::HardBounce, 'import', 'b-1', CarbonImmutable::parse('2026-12-15 12:00:00'));

    expect(EmailSuppression::query()->sole()->reason)->toBe(SuppressionReason::HardBounce)
        ->and($this->suppressions->blocks('asha@example.com', MessagePurpose::Service))->toBeTrue();
});

it('keeps a bounced address blocked for every email when a complaint follows', function () {
    $this->suppressions->recordFeedback('asha@example.com', EmailFeedbackType::HardBounce, 'import', 'b-1', CarbonImmutable::parse('2026-12-15 10:00:00'));
    $this->suppressions->recordFeedback('asha@example.com', EmailFeedbackType::Complaint, 'import', 'c-1', CarbonImmutable::parse('2026-12-15 12:00:00'));

    expect(EmailSuppression::query()->sole()->reason)->toBe(SuppressionReason::HardBounce)
        ->and($this->suppressions->blocks('asha@example.com', MessagePurpose::Service))->toBeTrue();
});

it('suppresses soft bounces only once they repeat within the window', function () {
    $bounce = fn (string $id, string $at) => $this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::SoftBounce, 'import', $id, CarbonImmutable::parse($at));

    $bounce('s-0', '2026-11-01 10:00:00');
    $bounce('s-1', '2026-11-20 10:00:00');
    $bounce('s-2', '2026-12-01 10:00:00');

    expect(EmailSuppression::query()->count())->toBe(0);

    $bounce('s-3', '2026-12-15 10:00:00');

    expect(EmailSuppression::query()->sole())->reason->toBe(SuppressionReason::RepeatedSoftBounce);
});

it('finds repeated soft bounces whatever order the reports arrive in', function () {
    $bounce = fn (string $id, string $at) => $this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::SoftBounce, 'import', $id, CarbonImmutable::parse($at));

    $bounce('s-3', '2026-12-15 10:00:00');
    $bounce('s-1', '2026-11-20 10:00:00');
    $bounce('s-0', '2026-11-01 10:00:00');

    expect(EmailSuppression::query()->count())->toBe(0);

    $bounce('s-2', '2026-12-01 10:00:00');

    expect(EmailSuppression::query()->sole())->reason->toBe(SuppressionReason::RepeatedSoftBounce)->suppressed_at->toDateTimeString()->toBe('2026-12-15 10:00:00');
});

it('counts only soft bounces since the address was last allowed again', function () {
    $bounce = fn (string $id, string $at) => $this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::SoftBounce, 'import', $id, CarbonImmutable::parse($at));
    $bounce('s-1', '2026-12-10 10:00:00');
    $bounce('s-2', '2026-12-11 10:00:00');
    $bounce('s-3', '2026-12-12 10:00:00');
    $this->suppressions->lift(EmailSuppression::query()->sole(), 'Mailbox fixed', $this->manager);
    $this->travelTo('2026-12-16 12:00:00');

    $bounce('s-4', '2026-12-16 11:00:00');
    $bounce('s-5', '2026-12-16 11:10:00');

    expect(EmailSuppression::query()->sole()->isActive())->toBeFalse();

    $bounce('s-6', '2026-12-16 11:20:00');

    expect(EmailSuppression::query()->sole())->isActive()->toBeTrue()->lift_note->toBeNull()->lifted_by_user_id->toBeNull();
});

it('keeps each report once', function () {
    $at = CarbonImmutable::parse('2026-12-15 10:00:00');

    expect($this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::SoftBounce, 'import', 'same', $at))->not->toBeNull()
        ->and($this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::SoftBounce, 'import', 'same', $at))->toBeNull()
        ->and($this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::SoftBounce, 'webhook', 'same', $at))->not->toBeNull()
        ->and(EmailFeedbackEvent::query()->count())->toBe(2);
});

it('keeps the worst report on the email that bounced', function () {
    $contact = Contact::factory()->withEmail('ravi@example.com')->create();
    $message = sentEmailTo($contact, '2026-12-15 09:00:00');

    $this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::SoftBounce, 'import', 's-1', CarbonImmutable::parse('2026-12-15 09:05:00'));
    $this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::Complaint, 'import', 'c-1', CarbonImmutable::parse('2026-12-15 10:00:00'));
    $this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::SoftBounce, 'import', 's-2', CarbonImmutable::parse('2026-12-15 11:00:00'));

    expect($message->fresh())->feedback->toBe(EmailFeedbackType::Complaint)->feedback_at->toDateTimeString()->toBe('2026-12-15 10:00:00');
});

it('refuses a report without an email address', function (string $email) {
    $this->suppressions->recordFeedback($email, EmailFeedbackType::HardBounce, 'import', 'x', CarbonImmutable::now());
})->with(['', 'not-an-address', 'ravi@'])->throws(ValidationException::class, 'is not an email address');

it('keeps each organization\'s list to itself', function () {
    $this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::HardBounce, 'import', 'b-1', CarbonImmutable::now());
    $other = Organization::factory()->create();
    TenantContext::set($other);
    $contact = Contact::factory()->withEmail('ravi@example.com')->create();
    $message = sentEmailTo($contact, '2026-12-15 09:00:00');
    TenantContext::set($this->organization);

    $this->suppressions->recordFeedback('ravi@example.com', EmailFeedbackType::Complaint, 'import', 'c-1', CarbonImmutable::now());

    expect($message->fresh()->feedback)->toBeNull();

    TenantContext::set($other);

    expect($this->suppressions->blocks('ravi@example.com', MessagePurpose::Marketing))->toBeFalse()
        ->and(EmailSuppression::query()->count())->toBe(0);
});

it('stops emailing an address by hand, once', function () {
    $suppression = $this->suppressions->suppress(' Meera@Example.com', 'Asked by phone not to be emailed', $this->manager);

    expect($suppression)
        ->masked_email->toBe('m***@example.com')
        ->reason->toBe(SuppressionReason::Manual)
        ->source->toBe('manual')
        ->detail->toBe('Asked by phone not to be emailed')
        ->created_by_user_id->toBe($this->manager->id)
        ->and($this->suppressions->blocks('meera@example.com', MessagePurpose::Service))->toBeTrue()
        ->and(AuditLog::query()->where('action', 'email_suppression.added')->sole()->user_id)->toBe($this->manager->id);

    expect(fn () => $this->suppressions->suppress('meera@example.com', null, $this->manager))->toThrow(ValidationException::class, 'already suppressed')
        ->and(fn () => $this->suppressions->suppress('meera', null, $this->manager))->toThrow(ValidationException::class, 'Enter an email address');
});

it('emails an address again only with a reason, and keeps the record', function () {
    $suppression = EmailSuppression::factory()->forEmail('asha@example.com')->create(['reason' => SuppressionReason::Complaint]);

    expect(fn () => $this->suppressions->lift($suppression, '  ', $this->manager))->toThrow(ValidationException::class, 'they marked one as spam');

    $this->suppressions->lift($suppression, 'Asked by email on 15 Dec to get offers again', $this->manager);

    expect($suppression->fresh())
        ->isActive()->toBeFalse()
        ->lifted_at->toDateTimeString()->toBe('2026-12-16 10:00:00')
        ->lifted_by_user_id->toBe($this->manager->id)
        ->lift_note->toBe('Asked by email on 15 Dec to get offers again')
        ->and($this->suppressions->blocks('asha@example.com', MessagePurpose::Marketing))->toBeFalse()
        ->and(AuditLog::query()->where('action', 'email_suppression.lifted')->sole()->user_id)->toBe($this->manager->id)
        ->and(fn () => $this->suppressions->lift($suppression->fresh(), 'Again', $this->manager))->toThrow(ValidationException::class, 'not suppressed any more');

    $this->suppressions->suppress('asha@example.com', null, $this->manager);

    expect(EmailSuppression::query()->sole())->isActive()->toBeTrue()->reason->toBe(SuppressionReason::Manual)->lift_note->toBeNull();
});

it('reads a provider\'s bounce and complaint export, once', function () {
    $contact = Contact::factory()->withEmail('priya@example.com')->create();
    $message = sentEmailTo($contact, '2026-12-14 09:00:00');
    $file = bounceFile([
        ['Recipient', 'Event', 'Timestamp', 'Diagnostic'],
        ['priya@example.com', 'Permanent', '2026-12-14T16:00:00+05:30', '550 user unknown'],
        ['asha@example.com', 'spamreport', '1765872000', ''],
        ['ravi@example.com', 'transient', '15/12/2026', 'mailbox full'],
        ['not-an-address', 'bounce', '', ''],
        ['meera@example.com', 'opened', '', ''],
        ['kiran@example.com', 'bounce', 'yesterday-ish', ''],
        ['kiran@example.com', 'bounce', '2026-12-20 10:00:00', ''],
    ]);

    $result = $this->suppressions->import($file, 'bounces.csv', $this->manager);

    expect($result)->toMatchArray(['read' => 7, 'recorded' => 3, 'already_kept' => 0, 'suppressed' => 2, 'failed' => 4])
        ->and(collect($result['errors'])->pluck('row')->all())->toBe([5, 6, 7, 8])
        ->and($result['errors'][1]['message'])->toBe('"opened" is not a bounce or a complaint.')
        ->and($result['errors'][3]['message'])->toBe('2026-12-20 is in the future.')
        ->and(EmailSuppression::query()->orderBy('id')->get()->map(fn (EmailSuppression $suppression): array => [$suppression->masked_email, $suppression->reason, $suppression->suppressed_at->toDateTimeString()])->all())
        ->toBe([
            ['p***@example.com', SuppressionReason::HardBounce, '2026-12-14 10:30:00'],
            ['a***@example.com', SuppressionReason::Complaint, '2025-12-16 08:00:00'],
        ])
        ->and($message->fresh()->feedback)->toBe(EmailFeedbackType::HardBounce)
        ->and(EmailFeedbackEvent::query()->where('type', EmailFeedbackType::SoftBounce)->sole())->occurred_at->toDateTimeString()->toBe('2026-12-15 00:00:00')->detail->toBe('mailbox full')
        ->and(AuditLog::query()->where('action', 'email_suppression.imported')->sole()->description)->toBe('Bounce and complaint file "bounces.csv" read: 3 reports, 2 addresses suppressed');

    expect($this->suppressions->import($file, 'bounces.csv', $this->manager))->toMatchArray(['recorded' => 0, 'already_kept' => 3, 'suppressed' => 0])
        ->and(EmailFeedbackEvent::query()->count())->toBe(3);
});

it('refuses a bounce file it cannot read', function (Closure $file, string $name, string $message) {
    expect(fn () => $this->suppressions->import($file(), $name, $this->manager))->toThrow(ValidationException::class, $message);
})->with([
    'not a spreadsheet' => [fn (): string => bounceFile([['Email', 'Type']]), 'bounces.pdf', 'Upload a CSV or Excel'],
    'no kind column' => [fn (): string => bounceFile([['Email', 'Date'], ['priya@example.com', '2026-12-14']]), 'bounces.csv', 'needs an address column'],
    'no address column' => [fn (): string => bounceFile([['Name', 'Type'], ['Priya', 'bounce']]), 'bounces.csv', 'needs an address column'],
]);

it('refuses a bounce file with too many rows', function () {
    config(['fynnhub.marketing.suppression_import_max_rows' => 2]);
    $file = bounceFile([['Email', 'Type'], ['a@example.com', 'bounce'], ['b@example.com', 'bounce'], ['c@example.com', 'bounce']]);

    expect(fn () => $this->suppressions->import($file, 'bounces.csv', $this->manager))->toThrow(ValidationException::class, 'more than 2 rows')
        ->and(EmailFeedbackEvent::query()->count())->toBe(0);
});
