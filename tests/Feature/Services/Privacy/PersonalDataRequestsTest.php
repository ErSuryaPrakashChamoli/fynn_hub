<?php

use App\Enums\DeliveryStatus;
use App\Enums\EmailFeedbackType;
use App\Enums\ImportRowStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessagePurpose;
use App\Enums\PoolEntryStatus;
use App\Enums\SkipReason;
use App\Enums\StatusHistoryKind;
use App\Enums\UserRole;
use App\Enums\WorkflowRunStatus;
use App\Enums\WorkflowTrigger;
use App\Models\AuditLog;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\EmailFeedbackEvent;
use App\Models\EmailSuppression;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadImportRow;
use App\Models\LeadPoolEntry;
use App\Models\LeadSubmission;
use App\Models\MarketingMessage;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowRun;
use App\Services\Marketing\EmailSuppressions;
use App\Services\Marketing\LinkTracker;
use App\Services\Marketing\Workflows\WorkflowEngine;
use App\Services\Privacy\PersonalDataRequests;
use App\Support\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->requests = app(PersonalDataRequests::class);
    $this->owner = User::factory()->role(UserRole::Owner)->create();
    $this->contact = Contact::factory()->withMobile('9876543210')->withEmail('riya@example.com')->create(['name' => 'Riya Sen']);
    $this->lead = Lead::factory()->create([
        'contact_id' => $this->contact->id, 'customer_name' => 'Riya Sen', 'city' => 'Pune', 'pincode' => '411001',
        'monthly_income' => 85000, 'company_name' => 'Sen Traders', 'extra' => ['pan' => 'ABCDE1234F'],
        'review_note' => 'Spoke to Riya', 'meta_lead_id' => 'meta-991', 'lms_record_id' => 'LMS-77',
    ]);
    $this->submission = LeadSubmission::factory()->create(['lead_id' => $this->lead->id, 'form_name' => 'Home loan', 'payload' => ['full_name' => 'Riya Sen', 'phone' => '9876543210']]);
    $this->lead->attributions()->create(['lead_submission_id' => $this->submission->id, 'utm_campaign' => 'diwali', 'page_url' => 'https://example.com/apply?name=riya', 'referrer' => 'https://mail.example.com/riya', 'click_ids' => ['gclid' => 'Cj0KCQiA_riya_click']]);
    $this->lead->statusChanges()->create(['kind' => StatusHistoryKind::Lms, 'label' => 'Called', 'description' => 'Riya asked for a call after 6', 'occurred_at' => now()->subDay()]);
    ConsentRecord::factory()->create(['contact_id' => $this->contact->id, 'lead_id' => $this->lead->id, 'evidence' => ['ip' => '203.0.113.9', 'page' => 'https://example.com/apply']]);
});

/**
 * Work still waiting for the person: an LMS delivery, a queued message, a
 * running workflow and an open pool entry, next to finished ones.
 *
 * @return array<string, mixed>
 */
function pendingWorkFor(Lead $lead): array
{
    $message = fn (MarketingMessageStatus $status): MarketingMessage => MarketingMessage::query()->create([
        'workspace_id' => $lead->workspace_id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'channel' => 'email',
        'purpose' => MessagePurpose::Marketing, 'status' => $status, 'recipient' => 'riya@example.com', 'sent_at' => $status === MarketingMessageStatus::Sent ? now() : null,
    ]);

    $sent = $message(MarketingMessageStatus::Sent);
    app(LinkTracker::class)->record($sent, 'https://fynnedge.example/offer?name=riya');

    return [
        'delivered' => OutboundDelivery::factory()->create(['lead_id' => $lead->id, 'status' => DeliveryStatus::Delivered, 'payload' => ['data' => ['name' => 'Riya Sen']]]),
        'pending' => OutboundDelivery::factory()->create(['lead_id' => $lead->id, 'status' => DeliveryStatus::Retrying, 'payload' => ['data' => ['name' => 'Riya Sen']], 'next_attempt_at' => now()->addMinute()]),
        'sent' => $sent,
        'queued' => $message(MarketingMessageStatus::Queued),
        'run' => WorkflowRun::query()->create(['workspace_id' => $lead->workspace_id, 'workflow_id' => Workflow::factory()->create()->id, 'lead_id' => $lead->id, 'status' => WorkflowRunStatus::Active, 'step' => 0, 'next_run_at' => now()->addDay(), 'started_at' => now()]),
        'pool' => LeadPoolEntry::query()->create(['lead_id' => $lead->id, 'pool' => 'open_pool', 'status' => PoolEntryStatus::Open, 'opened_at' => now(), 'expires_at' => now()->addHour()]),
        'inbound' => InboundMessage::factory()->create(['lead_id' => $lead->id, 'body' => '{"name":"Riya Sen"}', 'headers' => ['user-agent' => ['Chrome']], 'ip_address' => '203.0.113.9']),
        'importRow' => LeadImportRow::query()->create(['lead_import_id' => LeadImport::factory()->create()->id, 'row_number' => 2, 'status' => ImportRowStatus::Created, 'lead_id' => $lead->id, 'values' => ['name' => 'Riya Sen']]),
    ];
}

it('erases everything that identifies the person, keeping their leads and stopping what was pending', function () {
    $work = pendingWorkFor($this->lead);
    $secondLead = Lead::factory()->create(['contact_id' => $this->contact->id, 'customer_name' => 'Riya S']);
    $someoneElse = Lead::factory()->create(['customer_name' => 'Arun Rao', 'city' => 'Delhi']);

    $summary = $this->requests->erase($this->contact, $this->owner, 'Asked by email on 12 Dec');

    expect($summary)->toBe([
        'leads' => [$this->lead->reference, $secondLead->reference],
        'lms_records' => ['LMS-77'],
        'deliveries_cancelled' => 1,
        'messages_cancelled' => 1,
        'workflows_stopped' => 1,
    ])
        ->and($this->contact->fresh())->name->toBeNull()->mobile->toBeNull()->mobile_hash->toBeNull()->mobile_last4->toBeNull()->email->toBeNull()->email_hash->toBeNull()->erased_at->not->toBeNull()
        ->and($this->lead->fresh())->customer_name->toBeNull()->city->toBeNull()->pincode->toBeNull()->monthly_income->toBeNull()->company_name->toBeNull()
        ->extra->toBeNull()->review_note->toBeNull()->meta_lead_id->toBeNull()->reference->toBe($this->lead->reference)->requested_amount->not->toBeNull()
        ->and($secondLead->fresh()->customer_name)->toBeNull()
        ->and($someoneElse->fresh())->customer_name->toBe('Arun Rao')->city->toBe('Delhi')
        ->and($this->submission->fresh())->payload->toBeNull()->form_name->toBe('Home loan')
        ->and($this->lead->attributions()->sole())->page_url->toBeNull()->referrer->toBeNull()->click_ids->toBeNull()->utm_campaign->toBe('diwali')
        ->and($this->lead->statusChanges()->where('label', 'Called')->sole()->description)->toBeNull()
        ->and($this->lead->statusChanges()->where('label', 'Personal data erased')->sole())->user_id->toBe($this->owner->id)->description->toBeNull()
        ->and(ConsentRecord::query()->sole())->evidence->toBeNull()->wording->not->toBeNull()
        ->and($work['delivered']->fresh())->status->toBe(DeliveryStatus::Delivered)->payload->toBeNull()
        ->and($work['pending']->fresh())->status->toBe(DeliveryStatus::Cancelled)->payload->toBeNull()->next_attempt_at->toBeNull()
        ->and($work['sent']->fresh())->status->toBe(MarketingMessageStatus::Sent)->recipient->toBeNull()->first_clicked_at->not->toBeNull()
        ->and($work['sent']->clicks()->sole()->url)->toBe('')
        ->and($work['queued']->fresh())->status->toBe(MarketingMessageStatus::Skipped)->skip_reason->toBe(SkipReason::Cancelled)
        ->and($work['run']->fresh())->status->toBe(WorkflowRunStatus::Stopped)->next_run_at->toBeNull()->end_reason->toBe('Personal data erased')
        ->and($work['pool']->fresh()->status)->toBe(PoolEntryStatus::Withdrawn)
        ->and($work['inbound']->fresh())->body->toBeNull()->headers->toBeNull()->ip_address->toBeNull()->body_pruned_at->not->toBeNull()
        ->and($work['importRow']->fresh()->values)->toBeNull();

    $audit = AuditLog::query()->where('action', 'contact.erased')->sole();
    expect($audit->properties['reason'])->toBe('Asked by email on 12 Dec')
        ->and(json_encode([$audit->description, $audit->properties]))->not->toContain('Riya')->not->toContain('9876543210');
});

it('keeps an erased person\'s address off the email list, without the address', function () {
    $sent = pendingWorkFor($this->lead)['sent'];
    $suppressions = app(EmailSuppressions::class);
    $suppressions->recordFeedback('riya@example.com', EmailFeedbackType::HardBounce, 'import', 'b-1', CarbonImmutable::now(), '550 <riya@example.com> unknown');

    expect($this->requests->export($this->contact, $this->owner))
        ->email_suppression->toMatchArray(['status' => 'not emailed', 'reason' => 'hard_bounce', 'lifted_at' => null])
        ->messages->{0}->reported_by_mail_server->toBe('hard_bounce');

    $this->requests->erase($this->contact, $this->owner, 'Asked by email on 12 Dec');

    expect(EmailSuppression::query()->sole())->masked_email->toBeNull()->detail->toBeNull()->email_hash->toBe(app(BlindIndex::class)->email('riya@example.com'))
        ->and(EmailFeedbackEvent::query()->sole())->detail->toBeNull()->marketing_message_id->toBe($sent->id)
        ->and($suppressions->blocks('riya@example.com', MessagePurpose::Service))->toBeTrue();
});

it('deletes what workflows told team members about the person, and nothing about others', function () {
    $workflow = Workflow::factory()->active()->create(['name' => 'Hot leads', 'steps' => [['type' => 'notify', 'user_ids' => [$this->owner->id], 'message' => 'Call within the hour']]]);
    $someoneElse = Lead::factory()->create(['customer_name' => 'Arun Rao']);

    foreach ([$this->lead, $someoneElse] as $lead) {
        app(WorkflowEngine::class)->enroll($lead, WorkflowTrigger::LeadReceived);
    }

    expect(DatabaseNotification::query()->count())->toBe(2);

    $workflow->delete();
    $this->requests->erase($this->contact, $this->owner, 'Asked by email on 12 Dec');

    expect(DatabaseNotification::query()->sole()->data['body'])->toBe('Arun Rao — Call within the hour');
});

it('refuses an erasure that cannot go ahead', function (Closure $arrange, string $reason, string $message) {
    $arrange($this);

    expect(fn () => $this->requests->erase($this->contact->fresh(), $this->owner, $reason))->toThrow(ValidationException::class, $message)
        ->and($this->lead->fresh()->customer_name)->toBe('Riya Sen');
})->with([
    'no reason given' => [fn () => null, ' ok ', 'Say why the data is erased'],
    'a member limited to some clients' => [fn () => TenantContext::restrictToWorkspaces([]), 'Asked by email', 'Only a member who sees every client'],
]);

it('erases a person only once', function () {
    $this->requests->erase($this->contact, $this->owner, 'Asked by email on 12 Dec');

    expect(fn () => $this->requests->erase($this->contact->fresh(), $this->owner, 'Asked again'))->toThrow(ValidationException::class, 'already erased')
        ->and(AuditLog::query()->where('action', 'contact.erased')->count())->toBe(1);
});

it('leaves exports to members who see every client', function () {
    TenantContext::restrictToWorkspaces([$this->lead->workspace_id]);

    expect(fn () => $this->requests->export($this->contact, $this->owner))->toThrow(ValidationException::class, 'Only a member who sees every client')
        ->and(AuditLog::query()->where('action', 'contact.data_exported')->exists())->toBeFalse();
});

it('exports everything held about the person, and records the export', function () {
    pendingWorkFor($this->lead)['sent']->update(['delivered_at' => '2026-12-16 10:05:00', 'read_at' => '2026-12-16 10:20:00']);

    $export = $this->requests->export($this->contact, $this->owner);

    expect($export['person'])->toMatchArray(['name' => 'Riya Sen', 'mobile' => '9876543210', 'email' => 'riya@example.com', 'erased_at' => null])
        ->and($export['enquiries'])->toHaveCount(1)
        ->and($export['enquiries'][0])->toMatchArray(['reference' => $this->lead->reference])
        ->and($export['enquiries'][0]['details'])->toMatchArray(['name' => 'Riya Sen', 'city' => 'Pune', 'pincode' => '411001', 'company_name' => 'Sen Traders', 'other' => ['pan' => 'ABCDE1234F']])
        ->and($export['enquiries'][0]['forms_submitted'][0])->toMatchArray(['form' => 'Home loan', 'answers' => ['full_name' => 'Riya Sen', 'phone' => '9876543210']])
        ->and($export['enquiries'][0]['how_it_reached_us'][0])->toMatchArray(['campaign' => 'diwali', 'page' => 'https://example.com/apply?name=riya', 'ad_click_ids' => ['gclid' => 'Cj0KCQiA_riya_click']])
        ->and($export['enquiries'][0]['history'][0])->toMatchArray(['what' => 'Called', 'note' => 'Riya asked for a call after 6'])
        ->and($export['consents'][0])->toMatchArray(['purpose' => 'lead_contact', 'status' => 'granted', 'wording' => 'I agree to be contacted about my loan enquiry.'])
        ->and(collect($export['messages'])->pluck('to')->all())->toBe(['riya@example.com', 'riya@example.com'])
        ->and(collect($export['messages'])->map(fn (array $message): array => [$message['delivered_at'], $message['read_at'], $message['replied_at']])->all())->toBe([
            ['2026-12-16T10:05:00+00:00', '2026-12-16T10:20:00+00:00', null],
            [null, null, null],
        ])
        ->and($export['email_suppression'])->toBeNull()
        ->and(collect($export['messages'])->pluck('links_followed.*.link')->all())->toBe([['https://fynnedge.example/offer?name=riya'], []])
        ->and(AuditLog::query()->where('action', 'contact.data_exported')->sole())->user_id->toBe($this->owner->id);
});
