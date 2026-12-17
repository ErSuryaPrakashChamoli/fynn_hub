<?php

use App\Enums\AlertSeverity;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Models\Alert;
use App\Models\Campaign;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\MarketingMessage;
use App\Models\Organization;
use App\Models\WhatsAppNumber;
use App\Models\Workspace;
use App\Services\Consent\ConsentLedger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.meta.app_id' => '1234',
        'fynnhub.meta.app_secret' => 'meta-app-secret',
        'fynnhub.meta.webhook_verify_token' => 'verify-me',
    ]);
    $this->number = WhatsAppNumber::factory()->create(['phone_number_id' => '106540352242922', 'business_account_id' => '102290129340398']);
    $this->lead = Lead::factory()->create(['contact_id' => Contact::factory()->withMobile('9876543210')->create(['name' => 'Asha Mehta'])->id]);
    $this->message = whatsAppMessageTo($this->lead, 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS');
    TenantContext::forget();
});

/**
 * A WhatsApp campaign message sent to the lead an hour ago.
 */
function whatsAppMessageTo(Lead $lead, string $wamid): MarketingMessage
{
    $campaign = Campaign::factory()->create(['channel' => MessageChannel::WhatsApp]);

    return MarketingMessage::query()->create([
        'workspace_id' => $campaign->workspace_id,
        'campaign_id' => $campaign->id,
        'contact_id' => $lead->contact_id,
        'lead_id' => $lead->id,
        'channel' => MessageChannel::WhatsApp,
        'purpose' => MessagePurpose::Marketing,
        'status' => MarketingMessageStatus::Sent,
        'provider' => 'whatsapp',
        'provider_message_id' => $wamid,
        'sent_at' => now()->subHour(),
    ]);
}

/**
 * Post a notification signed with the Meta app secret.
 *
 * @param  array<string, mixed>  $payload
 */
function postWhatsAppWebhook(array $payload, ?string $signature = null): TestResponse
{
    $body = json_encode($payload);
    $signature ??= 'sha256='.hash_hmac('sha256', $body, 'meta-app-secret');

    return test()->call('POST', '/api/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $signature], $body);
}

/**
 * A delivery report from the test number.
 *
 * @return array<string, mixed>
 */
function deliveryReport(string $status, string $at, string $wamid = 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS'): array
{
    return jsonFixture('whatsapp/webhook_status', ['WABA_ID' => '102290129340398', 'PHONE_NUMBER_ID' => '106540352242922', 'WAMID' => $wamid, 'STATUS' => $status, 'TIMESTAMP' => (string) CarbonImmutable::parse($at, 'Asia/Kolkata')->timestamp]);
}

/**
 * The person's WhatsApp marketing consent records, oldest first.
 *
 * @return list<string>
 */
function whatsAppConsent(Lead $lead): array
{
    return TenantContext::run($lead->organization_id, fn (): array => ConsentRecord::query()
        ->where('contact_id', $lead->contact_id)
        ->where('channel', ConsentChannel::WhatsApp)
        ->orderBy('id')
        ->get()
        ->map(fn (ConsentRecord $record): string => $record->status->value.' via '.$record->source->value)
        ->all());
}

it('answers Meta\'s subscription check with the challenge when the verify token matches', function () {
    $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444')
        ->assertOk()
        ->assertSeeText('1158201444');

    $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1')->assertForbidden();
});

it('refuses notifications without a valid app-secret signature and applies nothing', function (?string $signature) {
    postWhatsAppWebhook(deliveryReport('delivered', '2026-12-16 10:05'), $signature)->assertForbidden();

    expect(InboundMessage::query()->count())->toBe(0)
        ->and($this->message->fresh()->delivered_at)->toBeNull();
})->with([
    'forged' => ['sha256=forged'],
    'signed with another secret' => [fn () => 'sha256='.hash_hmac('sha256', json_encode(deliveryReport('delivered', '2026-12-16 10:05')), 'another-secret')],
    'missing' => [''],
]);

it('records when a message was delivered and read, each once', function () {
    postWhatsAppWebhook(deliveryReport('sent', '2026-12-16 10:01'))->assertOk()->assertSeeText('EVENT_RECEIVED');
    postWhatsAppWebhook(deliveryReport('delivered', '2026-12-16 10:05'))->assertOk();
    postWhatsAppWebhook(deliveryReport('read', '2026-12-16 10:20'))->assertOk();
    postWhatsAppWebhook(deliveryReport('delivered', '2026-12-16 10:30'))->assertOk();
    postWhatsAppWebhook(deliveryReport('read', '2026-12-16 10:40'))->assertOk();

    expect($this->message->fresh())
        ->status->toBe(MarketingMessageStatus::Sent)
        ->delivered_at->toEqual(CarbonImmutable::parse('2026-12-16 10:05', 'Asia/Kolkata'))
        ->read_at->toEqual(CarbonImmutable::parse('2026-12-16 10:20', 'Asia/Kolkata'));
});

it('counts a message read before its delivery report arrives as delivered', function () {
    postWhatsAppWebhook(deliveryReport('read', '2026-12-16 10:20'))->assertOk();
    postWhatsAppWebhook(deliveryReport('delivered', '2026-12-16 10:05'))->assertOk();

    expect($this->message->fresh())
        ->delivered_at->toEqual(CarbonImmutable::parse('2026-12-16 10:20', 'Asia/Kolkata'))
        ->read_at->toEqual(CarbonImmutable::parse('2026-12-16 10:20', 'Asia/Kolkata'));
});

it('marks a message WhatsApp could not deliver as failed, with the reason', function () {
    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_status_failed', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS', 'TIMESTAMP' => '1797400000', 'CODE' => '131026', 'TITLE' => 'Message undeliverable', 'DETAILS' => 'Message Undeliverable.']))->assertOk();

    expect($this->message->fresh())
        ->status->toBe(MarketingMessageStatus::Failed)
        ->error->toBe('WhatsApp could not deliver it (131026): Message Undeliverable.')
        ->and(whatsAppConsent($this->lead))->toBe([]);
});

it('keeps a delivered message delivered when a failure report follows', function () {
    postWhatsAppWebhook(deliveryReport('delivered', '2026-12-16 10:05'))->assertOk();
    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_status_failed', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS', 'TIMESTAMP' => '1797400000', 'CODE' => '131026', 'TITLE' => 'Message undeliverable', 'DETAILS' => 'Message Undeliverable.']))->assertOk();

    expect($this->message->fresh())->status->toBe(MarketingMessageStatus::Sent)->error->toBeNull();
});

it('withdraws WhatsApp marketing consent when a failure says the person stopped marketing messages', function () {
    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_status_failed', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS', 'TIMESTAMP' => '1797400000', 'CODE' => '131050', 'TITLE' => 'Unable to deliver the message', 'DETAILS' => 'User has stopped receiving marketing messages']))->assertOk();

    expect($this->message->fresh()->status)->toBe(MarketingMessageStatus::Failed)
        ->and(whatsAppConsent($this->lead))->toBe(['withdrawn via channel_opt_out']);

    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_text', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'FROM' => '919876543210', 'INCOMING_ID' => 'wamid.STOP', 'TIMESTAMP' => '1797400000', 'BODY' => 'STOP']))->assertOk();

    expect(whatsAppConsent($this->lead))->toBe(['withdrawn via channel_opt_out'])
        ->and(InboundMessage::query()->where('channel', InboundChannel::WhatsAppReply)->sole()->status_reason)->toBe('Stop word: WhatsApp marketing consent was already withdrawn.');
});

it('records a reply once, linked to the message replied to, without its text', function () {
    $payload = jsonFixture('whatsapp/webhook_button', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS', 'FROM' => '919876543210', 'INCOMING_ID' => 'wamid.REPLY1', 'TIMESTAMP' => (string) CarbonImmutable::parse('2026-12-16 10:45', 'Asia/Kolkata')->timestamp, 'BUTTON' => 'Call me back']);

    postWhatsAppWebhook($payload)->assertOk();
    postWhatsAppWebhook($payload)->assertOk();

    $reply = InboundMessage::query()->where('channel', InboundChannel::WhatsAppReply)->sole();
    expect($this->message->fresh()->replied_at)->toEqual(CarbonImmutable::parse('2026-12-16 10:45', 'Asia/Kolkata'))
        ->and($reply)
        ->external_id->toBe('wamid.REPLY1')
        ->organization_id->toBe($this->organization->id)
        ->lead_id->toBe($this->lead->id)
        ->status->toBe(InboundStatus::Processed)
        ->and(json_decode($reply->body, true))->toBe(['type' => 'button', 'opt_out' => false, 'in_reply_to' => $this->message->id])
        ->and(InboundMessage::query()->where('channel', InboundChannel::WhatsAppWebhook)->latest('id')->first())
        ->organization_id->toBeNull()
        ->status_reason->toBe('0 applied, 1 already received, 0 opt-out(s), 0 ignored.')
        ->and(InboundMessage::query()->pluck('body')->implode(' '))->not->toContain('Call me back')->not->toContain('9876543210')
        ->and(whatsAppConsent($this->lead))->toBe([]);
});

it('keeps the time of the first reply', function () {
    $reply = fn (string $id, string $at): array => jsonFixture('whatsapp/webhook_button', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS', 'FROM' => '919876543210', 'INCOMING_ID' => $id, 'TIMESTAMP' => (string) CarbonImmutable::parse($at, 'Asia/Kolkata')->timestamp, 'BUTTON' => 'Call me back']);

    postWhatsAppWebhook($reply('wamid.FIRST', '2026-12-16 10:45'))->assertOk();
    postWhatsAppWebhook($reply('wamid.SECOND', '2026-12-16 10:50'))->assertOk();

    expect($this->message->fresh()->replied_at)->toEqual(CarbonImmutable::parse('2026-12-16 10:45', 'Asia/Kolkata'));
});

it('takes a report time from the future as now', function () {
    postWhatsAppWebhook(deliveryReport('delivered', '2026-12-17 09:00'))->assertOk();

    expect($this->message->fresh()->delivered_at)->toEqual(CarbonImmutable::now());
});

it('ignores notifications about anything but WhatsApp business accounts', function () {
    postWhatsAppWebhook(['object' => 'page'] + deliveryReport('delivered', '2026-12-16 10:05'))->assertOk();

    expect($this->message->fresh()->delivered_at)->toBeNull();
});

it('links a reply without context to the latest WhatsApp message sent to the person', function () {
    TenantContext::run($this->organization, fn () => MarketingMessage::query()->create(['workspace_id' => $this->message->workspace_id, 'contact_id' => $this->lead->contact_id, 'lead_id' => $this->lead->id, 'channel' => MessageChannel::Email, 'purpose' => MessagePurpose::Marketing, 'status' => MarketingMessageStatus::Sent, 'sent_at' => now()->subMinute()]));

    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_text', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'FROM' => '919876543210', 'INCOMING_ID' => 'wamid.REPLY2', 'TIMESTAMP' => '1797400000', 'BODY' => 'Is the rate fixed?']))->assertOk();

    expect($this->message->fresh()->replied_at)->not->toBeNull()
        ->and(json_decode(InboundMessage::query()->where('channel', InboundChannel::WhatsAppReply)->sole()->body, true))->toBe(['type' => 'text', 'opt_out' => false, 'in_reply_to' => $this->message->id]);
});

it('does not link a reply to a message sent more than 30 days before', function () {
    TenantContext::run($this->organization, fn () => $this->message->update(['sent_at' => now()->subDays(31)]));

    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_text', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'FROM' => '919876543210', 'INCOMING_ID' => 'wamid.LATE', 'TIMESTAMP' => '1797400000', 'BODY' => 'Is the offer still on?']))->assertOk();

    expect($this->message->fresh()->replied_at)->toBeNull()
        ->and(InboundMessage::query()->where('channel', InboundChannel::WhatsAppReply)->sole())
        ->lead_id->toBe($this->lead->id)
        ->status_reason->toBe('Message that answers no message FLI sent in the last 30 days.');
});

it('withdraws WhatsApp marketing consent when the person replies with a stop word', function (string $text, bool $stops) {
    TenantContext::run($this->organization, fn () => ConsentRecord::factory()->create(['contact_id' => $this->lead->contact_id, 'purpose' => ConsentPurpose::Marketing, 'channel' => ConsentChannel::WhatsApp, 'status' => ConsentStatus::Granted, 'source' => ConsentSource::Import, 'captured_at' => now()->subDay()]));
    $payload = jsonFixture('whatsapp/webhook_text', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'FROM' => '919876543210', 'INCOMING_ID' => 'wamid.REPLY3', 'TIMESTAMP' => '1797400000', 'BODY' => $text]);

    postWhatsAppWebhook($payload)->assertOk();

    expect(whatsAppConsent($this->lead))->toBe($stops ? ['granted via import', 'withdrawn via channel_opt_out'] : ['granted via import']);
    expect(TenantContext::run($this->organization, fn (): bool => app(ConsentLedger::class)->refuses($this->lead->contact_id, ConsentPurpose::Marketing, ConsentChannel::WhatsApp)))->toBe($stops);
})->with([
    'STOP' => ['STOP', true],
    'Stop. in another case' => [' Stop. ', true],
    'stop promotions' => ['Stop promotions', true],
    'unsubscribe' => ['unsubscribe', true],
    'a question' => ['Please stop calling after 6pm', false],
    'a thank-you' => ['Thanks', false],
]);

it('records a stop reply as an unsubscribe from the message replied to', function () {
    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_button', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '106540352242922', 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS', 'FROM' => '919876543210', 'INCOMING_ID' => 'wamid.REPLY4', 'TIMESTAMP' => '1797400000', 'BUTTON' => 'Stop promotions']))->assertOk();

    expect(TenantContext::run($this->organization, fn () => ConsentRecord::query()->sole()))
        ->source->toBe(ConsentSource::ChannelOptOut)
        ->lead_id->toBe($this->lead->id)
        ->evidence->toBe(['marketing_message_id' => $this->message->id])
        ->wording->toBe('replied "Stop promotions" on WhatsApp');
});

it('withdraws consent when the person stops marketing messages in WhatsApp, and only records a resume', function () {
    $preference = fn (string $choice, int $at, string $category = 'marketing_messages'): array => jsonFixture('whatsapp/webhook_user_preferences', ['WABA_ID' => '102290129340398', 'PHONE_NUMBER_ID' => '106540352242922', 'FROM' => '919876543210', 'CHOICE' => $choice, 'TIMESTAMP' => (string) $at, 'CATEGORY' => $category]);

    postWhatsAppWebhook($preference('stop', 1797300000, 'service_messages'))->assertOk();
    expect(whatsAppConsent($this->lead))->toBe([]);

    postWhatsAppWebhook($preference('stop', 1797400000))->assertOk();
    postWhatsAppWebhook($preference('stop', 1797400000))->assertOk();
    postWhatsAppWebhook($preference('resume', 1797400100))->assertOk();

    expect(whatsAppConsent($this->lead))->toBe(['withdrawn via channel_opt_out'])
        ->and(InboundMessage::query()->where('channel', InboundChannel::WhatsAppReply)->orderBy('id')->get()->map(fn (InboundMessage $row): string => $row->event.': '.$row->status_reason)->all())->toBe([
            'whatsapp.preference_stop: WhatsApp marketing consent withdrawn.',
            'whatsapp.preference_resume: Chose to receive marketing messages again. Recorded only: marketing consent is not restored by this.',
        ]);
});

it('leaves consent as it is when the person only chooses to resume marketing messages', function () {
    TenantContext::run($this->organization, fn () => ConsentRecord::factory()->create(['contact_id' => $this->lead->contact_id, 'purpose' => ConsentPurpose::Marketing, 'channel' => ConsentChannel::WhatsApp, 'status' => ConsentStatus::Granted, 'source' => ConsentSource::Import, 'captured_at' => now()->subDay()]));

    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_user_preferences', ['WABA_ID' => '102290129340398', 'PHONE_NUMBER_ID' => '106540352242922', 'FROM' => '919876543210', 'CHOICE' => 'resume', 'TIMESTAMP' => '1797400000', 'CATEGORY' => 'marketing_messages']))->assertOk();

    expect(whatsAppConsent($this->lead))->toBe(['granted via import']);
});

it('finds the number by its business account when a preference report names no phone number', function () {
    $payload = jsonFixture('whatsapp/webhook_user_preferences', ['WABA_ID' => '102290129340398', 'PHONE_NUMBER_ID' => '106540352242922', 'FROM' => '919876543210', 'CHOICE' => 'stop', 'TIMESTAMP' => '1797400000', 'CATEGORY' => 'marketing_messages']);
    unset($payload['entry'][0]['changes'][0]['value']['metadata']);

    postWhatsAppWebhook($payload)->assertOk();

    expect(whatsAppConsent($this->lead))->toBe(['withdrawn via channel_opt_out']);
});

it('ignores updates for numbers no organization connected, and raises an alert', function () {
    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_status', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => '999999999999999', 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS', 'STATUS' => 'delivered', 'TIMESTAMP' => '1797400000']))->assertOk();

    expect($this->message->fresh()->delivered_at)->toBeNull()
        ->and(Alert::query()->withoutGlobalScopes()->sole())
        ->key->toBe('whatsapp.number_not_connected')
        ->organization_id->toBeNull()
        ->severity->toBe(AlertSeverity::Warning);
});

it('never applies a report or reply to another client\'s message', function () {
    $other = TenantContext::run($this->organization, fn () => WhatsAppNumber::factory()->create(['phone_number_id' => '206540352242922', 'workspace_id' => Workspace::factory()->create(['organization_id' => $this->organization->id])->id]));

    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_status', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => $other->phone_number_id, 'WAMID' => 'wamid.HBgMOTE5ODc2NTQzMjEwFQIAERgS', 'STATUS' => 'delivered', 'TIMESTAMP' => '1797400000']))->assertOk();
    postWhatsAppWebhook(jsonFixture('whatsapp/webhook_text', ['WABA_ID' => '1', 'PHONE_NUMBER_ID' => $other->phone_number_id, 'FROM' => '919876543210', 'INCOMING_ID' => 'wamid.OTHER', 'TIMESTAMP' => '1797400000', 'BODY' => 'Hello']))->assertOk();

    expect($this->message->fresh())->delivered_at->toBeNull()->replied_at->toBeNull();
});

it('never applies a report to another organization\'s message with the same ID', function () {
    $other = Organization::factory()->create();
    $theirs = TenantContext::run($other, fn (): MarketingMessage => whatsAppMessageTo(Lead::factory()->create(), 'wamid.SHARED'));

    postWhatsAppWebhook(deliveryReport('delivered', '2026-12-16 10:05', 'wamid.SHARED'))->assertOk();

    expect(MarketingMessage::query()->withoutGlobalScopes()->find($theirs->id)->delivered_at)->toBeNull()
        ->and(InboundMessage::query()->sole()->status_reason)->toBe('0 applied, 0 already received, 0 opt-out(s), 1 ignored.');
});

it('keeps only counts of the notification itself', function () {
    postWhatsAppWebhook(deliveryReport('delivered', '2026-12-16 10:05'))->assertOk();

    expect(InboundMessage::query()->sole())
        ->channel->toBe(InboundChannel::WhatsAppWebhook)
        ->event->toBe('whatsapp.whatsapp_business_account')
        ->signature_valid->toBeTrue()
        ->status_reason->toBe('1 applied, 0 already received, 0 opt-out(s), 0 ignored.')
        ->and(json_decode(InboundMessage::query()->sole()->body, true))->toBe(['object' => 'whatsapp_business_account', 'statuses' => 1, 'replies' => 0, 'preferences' => 0]);
});
