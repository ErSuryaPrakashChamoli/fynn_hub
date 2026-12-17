<?php

use App\Enums\CampaignStatus;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
use App\Enums\EmailFeedbackType;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\SkipReason;
use App\Jobs\ProcessCampaign;
use App\Mail\MarketingEmail;
use App\Models\AudienceSegment;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Marketing\CampaignManager;
use App\Services\Marketing\EmailSuppressions;
use App\Services\Marketing\MessageSender;
use App\Support\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
    $this->manager = User::factory()->create();
});

/**
 * A lead whose person said yes to email marketing.
 *
 * @param  array<string, mixed>  $contact
 */
function consentingLead(array $contact = [], ConsentStatus $status = ConsentStatus::Granted): Lead
{
    $lead = Lead::factory()->create(['contact_id' => Contact::factory()->create($contact)->id, 'customer_name' => $contact['name'] ?? 'Ravi Kumar']);

    ConsentRecord::factory()->create([
        'contact_id' => $lead->contact_id,
        'purpose' => ConsentPurpose::Marketing,
        'channel' => ConsentChannel::Email,
        'status' => $status,
        'captured_at' => now()->subDay(),
    ]);

    return $lead;
}

/**
 * A campaign due to start now, as if scheduled a moment ago.
 *
 * @param  array<string, mixed>  $attributes
 */
function dueCampaign(array $attributes = []): Campaign
{
    return Campaign::factory()->create(['status' => CampaignStatus::Scheduled, 'scheduled_for' => now()->subSecond(), ...$attributes]);
}

it('sends a marketing email to each person who agreed, with their name and an unsubscribe link', function () {
    $yes = consentingLead(['name' => 'Asha Mehta', 'email' => 'asha@example.test']);
    consentingLead(status: ConsentStatus::Withdrawn);
    Lead::factory()->create();
    $campaign = dueCampaign();

    expect(app(CampaignManager::class)->process($campaign))->toBeNull();

    $message = MarketingMessage::query()->where('contact_id', $yes->contact_id)->sole();

    Mail::assertSent(MarketingEmail::class, 1);
    Mail::assertSent(MarketingEmail::class, function (MarketingEmail $mail) use ($message): bool {
        return $mail->hasTo('asha@example.test')
            && $mail->subjectLine === 'Home loan rates for Asha'
            && str_starts_with($mail->body, 'Hello Asha,')
            && str_contains((string) $mail->unsubscribeUrl, '/unsubscribe/'.$message->id.'?')
            && $mail->headers()->text['List-Unsubscribe'] === '<'.$mail->unsubscribeUrl.'>'
            && $mail->headers()->text['List-Unsubscribe-Post'] === 'List-Unsubscribe=One-Click';
    });

    expect($message)
        ->status->toBe(MarketingMessageStatus::Sent)
        ->recipient->toBe('asha@example.test')
        ->lead_id->toBe($yes->id)
        ->and(MarketingMessage::query()->where('status', MarketingMessageStatus::Skipped)->pluck('skip_reason')->map->value->sort()->values()->all())
        ->toBe([SkipReason::NoConsent->value, SkipReason::Refused->value])
        ->and($campaign->fresh())
        ->status->toBe(CampaignStatus::Sent)
        ->recipients->toBe(3)
        ->sent->toBe(1)
        ->skipped->toBe(2)
        ->failed->toBe(0)
        ->finished_at->not->toBeNull()
        ->next_run_at->toBeNull()
        ->and(AuditLog::query()->where('action', 'campaign.sent')->sole()->description)->toContain('1 sent, 2 skipped, 0 failed');
});

it('sends service messages without marketing consent and without an unsubscribe link', function () {
    $lead = Lead::factory()->create(['reference' => 'FH-26-000777']);
    $template = MessageTemplate::factory()->service()->create();

    app(CampaignManager::class)->process(dueCampaign(['message_template_id' => $template->id, 'purpose' => MessagePurpose::Service]));

    Mail::assertSent(MarketingEmail::class, fn (MarketingEmail $mail): bool => $mail->hasTo($lead->contact->email)
        && $mail->unsubscribeUrl === null
        && $mail->headers()->text === []
        && str_contains($mail->body, 'FH-26-000777'));
});

it('sends a marketing email\'s links through FynnHub\'s signed redirect, and a service email\'s as written', function () {
    $lead = consentingLead(['name' => 'Asha Mehta', 'email' => 'asha@example.test']);
    $body = "Hello {{first_name}},\n\nSee today's rates at https://fynnedge.example/rates?city=Pune&term=20.\n<b>Apply</b> (https://fynnedge.example/apply)";
    $marketing = MessageTemplate::factory()->create(['body' => $body]);
    $service = MessageTemplate::factory()->service()->create(['body' => 'Track it at https://fynnedge.example/status']);

    app(CampaignManager::class)->process(dueCampaign(['message_template_id' => $marketing->id]));
    app(CampaignManager::class)->process(dueCampaign(['message_template_id' => $service->id, 'purpose' => MessagePurpose::Service]));

    [$sent, $serviceMail] = Mail::sent(MarketingEmail::class)->all();
    $message = MarketingMessage::query()->where('lead_id', $lead->id)->where('purpose', MessagePurpose::Marketing)->sole();
    $rates = 'https://fynnedge.example/rates?city=Pune&term=20';

    expect(array_keys($sent->links))->toBe([$rates, 'https://fynnedge.example/apply'])
        ->and($sent->links[$rates])->toStartWith(route('marketing.link', ['message' => $message->id, 'url' => $rates]).'&signature=')
        ->and($serviceMail->links)->toBe([]);

    $sent->assertSeeInHtml('<a href="'.e($sent->links[$rates]).'" style="color:#2563eb;">'.e($rates).'</a>.', false)
        ->assertSeeInHtml('&lt;b&gt;Apply&lt;/b&gt; (<a href="'.e($sent->links['https://fynnedge.example/apply']).'"', false)
        ->assertDontSeeInHtml('<b>Apply</b>', false)
        ->assertSeeInText($rates.'.')
        ->assertDontSeeInText('/links/');
    $serviceMail->assertSeeInHtml('<a href="https://fynnedge.example/status" style="color:#2563eb;">', false);
});

it('does nothing before the scheduled time, or for drafts and cancelled campaigns', function (array $attributes) {
    consentingLead();
    $campaign = Campaign::factory()->create($attributes);

    expect(app(CampaignManager::class)->process($campaign))->toBeNull()
        ->and($campaign->fresh()->status)->toBe($attributes['status'])
        ->and(MarketingMessage::query()->count())->toBe(0);

    Mail::assertNothingSent();
})->with([
    'scheduled later' => [['status' => CampaignStatus::Scheduled, 'scheduled_for' => CarbonImmutable::now()->addDay()]],
    'draft' => [['status' => CampaignStatus::Draft]],
    'cancelled' => [['status' => CampaignStatus::Cancelled, 'scheduled_for' => CarbonImmutable::now()->subMinute()]],
]);

it('messages a person once, however many enquiries they have', function () {
    $lead = consentingLead();
    Lead::factory()->create(['contact_id' => $lead->contact_id]);
    $campaign = dueCampaign();

    app(CampaignManager::class)->process($campaign);
    $campaign->forceFill(['status' => CampaignStatus::Sending, 'audience_built_at' => null])->save();
    app(CampaignManager::class)->process($campaign);

    expect(MarketingMessage::query()->count())->toBe(1);
    Mail::assertSent(MarketingEmail::class, 1);
});

it('sends at the configured pace and checks consent again before each message', function () {
    config(['fynnhub.marketing.send_per_minute' => 1]);
    $first = consentingLead();
    $second = consentingLead();
    $campaign = dueCampaign();
    $manager = app(CampaignManager::class);

    $next = $manager->process($campaign);

    expect($campaign->fresh())
        ->status->toBe(CampaignStatus::Sending)
        ->sent->toBe(1)
        ->next_run_at->getTimestamp()->toBe($next->getTimestamp())
        ->and($next->diffInSeconds(now()->addMinute(), absolute: true))->toBeLessThan(2);

    ConsentRecord::factory()->create(['contact_id' => $second->contact_id, 'purpose' => ConsentPurpose::Marketing, 'channel' => ConsentChannel::Any, 'status' => ConsentStatus::Withdrawn]);
    $manager->process($campaign->fresh());

    expect(MarketingMessage::query()->where('contact_id', $second->contact_id)->sole())
        ->status->toBe(MarketingMessageStatus::Skipped)
        ->skip_reason->toBe(SkipReason::Refused)
        ->and(MarketingMessage::query()->where('contact_id', $first->contact_id)->sole()->status)->toBe(MarketingMessageStatus::Sent)
        ->and($campaign->fresh()->status)->toBe(CampaignStatus::Sent);
    Mail::assertSent(MarketingEmail::class, 1);
});

it('skips an address suppressed while the campaign runs', function () {
    config(['fynnhub.marketing.send_per_minute' => 1]);
    consentingLead(['email' => 'first@example.com', 'email_hash' => app(BlindIndex::class)->email('first@example.com')]);
    $second = consentingLead(['email' => 'second@example.com', 'email_hash' => app(BlindIndex::class)->email('second@example.com')]);
    $campaign = dueCampaign();
    $manager = app(CampaignManager::class);
    $manager->process($campaign);

    app(EmailSuppressions::class)->recordFeedback('second@example.com', EmailFeedbackType::HardBounce, 'import', 'b-1', CarbonImmutable::now());
    $manager->process($campaign->fresh());

    expect(MarketingMessage::query()->where('contact_id', $second->contact_id)->sole())
        ->status->toBe(MarketingMessageStatus::Skipped)
        ->skip_reason->toBe(SkipReason::Suppressed)
        ->and($campaign->fresh())->sent->toBe(1)->skipped->toBe(1);
    Mail::assertSent(MarketingEmail::class, 1);
});

it('retries a failed send later, then gives up', function () {
    config(['fynnhub.marketing.max_attempts' => 2]);
    Mail::shouldReceive('to')->andThrow(new RuntimeException('Connection refused'));
    consentingLead();
    $campaign = dueCampaign();
    $manager = app(CampaignManager::class);

    $next = $manager->process($campaign);
    $message = MarketingMessage::query()->sole();

    expect($message)
        ->status->toBe(MarketingMessageStatus::Queued)
        ->attempts->toBe(1)
        ->error->toContain('Connection refused')
        ->and($next->equalTo($message->not_before))->toBeTrue()
        ->and($message->not_before->diffInMinutes(now(), absolute: true))->toBeGreaterThanOrEqual(4.9);

    expect($manager->process($campaign->fresh()))->toEqual($next)
        ->and($message->fresh()->attempts)->toBe(1);

    $this->travelTo($next);
    $manager->process($campaign->fresh());

    expect($message->fresh())->status->toBe(MarketingMessageStatus::Failed)->attempts->toBe(2)
        ->and($campaign->fresh())->status->toBe(CampaignStatus::Sent)->failed->toBe(1);
});

it('waits for the morning to send SMS, and fails without an SMS provider', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 22:30', 'Asia/Kolkata'));
    $lead = consentingLead();
    ConsentRecord::factory()->create(['contact_id' => $lead->contact_id, 'purpose' => ConsentPurpose::Marketing, 'channel' => ConsentChannel::Sms, 'status' => ConsentStatus::Granted]);
    $template = MessageTemplate::factory()->create(['channel' => MessageChannel::Sms, 'subject' => null, 'provider_template' => '1107000000000000001']);
    $campaign = dueCampaign(['message_template_id' => $template->id, 'channel' => MessageChannel::Sms]);

    $next = app(CampaignManager::class)->process($campaign);

    expect($next->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))->toBe('2026-12-16 09:00')
        ->and(MarketingMessage::query()->sole()->status)->toBe(MarketingMessageStatus::Queued);

    $this->travelTo($next);
    app(CampaignManager::class)->process($campaign->fresh());

    expect(MarketingMessage::query()->sole())
        ->status->toBe(MarketingMessageStatus::Failed)
        ->error->toBe('No SMS provider is connected.');
});

it('schedules a draft, and starts it straight away when due', function () {
    Queue::fake();
    $campaign = Campaign::factory()->create();
    $at = CarbonImmutable::now()->addDay()->startOfMinute();

    app(CampaignManager::class)->schedule($campaign, $at, $this->manager);

    expect($campaign->fresh())
        ->status->toBe(CampaignStatus::Scheduled)
        ->scheduled_for->toEqual($at)
        ->scheduled_by_user_id->toBe($this->manager->id)
        ->and(AuditLog::query()->where('action', 'campaign.scheduled')->exists())->toBeTrue();
    Queue::assertNothingPushed();

    $now = Campaign::factory()->create();
    app(CampaignManager::class)->schedule($now, null, $this->manager);

    Queue::assertPushed(ProcessCampaign::class, fn (ProcessCampaign $job): bool => $job->campaignId === $now->id && $job->organizationId === $this->organization->id);
});

it('refuses to schedule what cannot be sent', function (Closure $campaign, ?Closure $at, string $message) {
    Queue::fake();

    expect(fn () => app(CampaignManager::class)->schedule($campaign(), $at?->__invoke(), $this->manager))
        ->toThrow(ValidationException::class, $message);
    Queue::assertNothingPushed();
})->with([
    'not a draft' => [fn () => Campaign::factory()->create(['status' => CampaignStatus::Sent]), null, 'Only a draft can be scheduled.'],
    'in the past' => [fn () => Campaign::factory()->create(), fn () => CarbonImmutable::now()->subMinutes(2), 'Choose a time from now up to a year ahead.'],
    'over a year ahead' => [fn () => Campaign::factory()->create(), fn () => CarbonImmutable::now()->addYear()->addDay(), 'Choose a time from now up to a year ahead.'],
    'template switched off' => [fn () => Campaign::factory()->create(['message_template_id' => MessageTemplate::factory()->create(['is_active' => false])->id]), null, 'The template is missing or switched off.'],
    'template for another channel' => [fn () => Campaign::factory()->create(['channel' => MessageChannel::WhatsApp, 'message_template_id' => MessageTemplate::factory()->create()->id]), null, 'The template is for Email, not WhatsApp.'],
    'template for another purpose' => [fn () => Campaign::factory()->create(['purpose' => MessagePurpose::Service]), null, 'The template is a marketing message; the campaign sends service messages.'],
    'email without a subject' => [fn () => Campaign::factory()->create(['message_template_id' => MessageTemplate::factory()->create(['subject' => null])->id]), null, 'An email template needs a subject.'],
    'template of another client' => [fn () => Campaign::factory()->create(['message_template_id' => MessageTemplate::factory()->create(['workspace_id' => Workspace::factory()->create()->id])->id, 'workspace_id' => AudienceSegment::factory()->create()->workspace_id]), null, 'The template belongs to another workspace.'],
    'no SMS provider' => [fn () => Campaign::factory()->create(['channel' => MessageChannel::Sms, 'message_template_id' => MessageTemplate::factory()->create(['channel' => MessageChannel::Sms])->id]), null, 'No SMS provider is connected.'],
]);

it('never sends a message twice, or one that was skipped', function (MarketingMessageStatus $status) {
    $lead = consentingLead();
    $campaign = dueCampaign(['status' => CampaignStatus::Sending]);
    $message = MarketingMessage::query()->create(['workspace_id' => $campaign->workspace_id, 'campaign_id' => $campaign->id, 'contact_id' => $lead->contact_id, 'lead_id' => $lead->id, 'channel' => 'email', 'purpose' => 'marketing', 'status' => $status]);

    app(MessageSender::class)->send($message, $campaign->template);

    expect($message->fresh()->status)->toBe($status);
    Mail::assertNothingSent();
})->with([MarketingMessageStatus::Sent, MarketingMessageStatus::Skipped, MarketingMessageStatus::Failed]);

it('cancels a campaign, skipping what was not sent yet', function () {
    config(['fynnhub.marketing.send_per_minute' => 1]);
    consentingLead();
    consentingLead();
    $campaign = dueCampaign();
    app(CampaignManager::class)->process($campaign);

    app(CampaignManager::class)->cancel($campaign->fresh(), $this->manager);

    expect($campaign->fresh())
        ->status->toBe(CampaignStatus::Cancelled)
        ->sent->toBe(1)
        ->skipped->toBe(1)
        ->next_run_at->toBeNull()
        ->and(MarketingMessage::query()->where('skip_reason', SkipReason::Cancelled)->count())->toBe(1)
        ->and(AuditLog::query()->where('action', 'campaign.cancelled')->exists())->toBeTrue()
        ->and(fn () => app(CampaignManager::class)->cancel($campaign->fresh(), $this->manager))
        ->toThrow(ValidationException::class, 'Only a scheduled or sending campaign can be cancelled.');
});

it('sends a test email with sample values to the team member, a limited number of times', function () {
    config(['fynnhub.marketing.test_sends_per_hour' => 2]);
    $template = MessageTemplate::factory()->create();
    $manager = app(CampaignManager::class);

    $manager->sendTest($template, $this->manager);
    $manager->sendTest($template, $this->manager);

    Mail::assertSent(MarketingEmail::class, fn (MarketingEmail $mail): bool => $mail->hasTo($this->manager->email) && $mail->subjectLine === '[Test] Home loan rates for Ananya');
    expect(fn () => $manager->sendTest($template, $this->manager))->toThrow(ValidationException::class, 'Too many test emails this hour.')
        ->and(fn () => $manager->sendTest(MessageTemplate::factory()->create(['channel' => MessageChannel::Sms]), User::factory()->create()))
        ->toThrow(ValidationException::class, 'Test sends are available for email templates.');
    Mail::assertSent(MarketingEmail::class, 2);
});

it('queues the campaigns that are due, every minute', function () {
    Queue::fake();
    $due = dueCampaign();
    $batchDue = Campaign::factory()->create(['status' => CampaignStatus::Sending, 'next_run_at' => now()->subSecond()]);
    $lost = Campaign::factory()->create(['status' => CampaignStatus::Sending, 'next_run_at' => null]);
    Campaign::factory()->create(['status' => CampaignStatus::Sending, 'next_run_at' => now()->addMinute()]);
    Campaign::factory()->create(['status' => CampaignStatus::Scheduled, 'scheduled_for' => now()->addMinute()]);
    Campaign::factory()->create();
    Campaign::factory()->create(['status' => CampaignStatus::Sent]);

    $this->artisan('fynnhub:campaigns-dispatch')->assertSuccessful();

    Queue::assertPushed(ProcessCampaign::class, 3);
    expect(Queue::pushed(ProcessCampaign::class)->pluck('campaignId')->sort()->values()->all())->toBe([$due->id, $batchDue->id, $lost->id]);
});

it('sends a campaign\'s batch from the queue in its own organization', function () {
    consentingLead();
    $campaign = dueCampaign();
    $job = new ProcessCampaign($campaign->id);
    TenantContext::forget();

    app()->call([$job, 'handle']);

    expect(TenantContext::run($this->organization, fn () => $campaign->fresh()->status))->toBe(CampaignStatus::Sent);
    Mail::assertSent(MarketingEmail::class, 1);
});
