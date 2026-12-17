<?php

use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
use App\Enums\MarketingMessageStatus;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\SkipReason;
use App\Enums\SuppressionReason;
use App\Models\Campaign;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\EmailSuppression;
use App\Models\MarketingMessage;
use App\Services\Marketing\SendingRules;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

function answerFrom(Contact $contact, ConsentStatus $status, ConsentChannel $channel = ConsentChannel::Email, ConsentPurpose $purpose = ConsentPurpose::Marketing, ?CarbonImmutable $at = null): ConsentRecord
{
    return ConsentRecord::factory()->create([
        'contact_id' => $contact->id,
        'purpose' => $purpose,
        'channel' => $channel,
        'status' => $status,
        'captured_at' => $at ?? now(),
    ]);
}

function sentMarketingTo(Contact $contact, int $count, CarbonImmutable $at): void
{
    $campaign = Campaign::factory()->create();

    foreach (range(1, $count) as $index) {
        MarketingMessage::query()->create([
            'workspace_id' => $campaign->workspace_id,
            'campaign_id' => $index === 1 ? $campaign->id : null,
            'contact_id' => $contact->id,
            'channel' => MessageChannel::Email,
            'purpose' => MessagePurpose::Marketing,
            'status' => MarketingMessageStatus::Sent,
            'sent_at' => $at,
        ]);
    }
}

it('sends marketing only to people whose latest answer on the channel is yes', function () {
    $rules = app(SendingRules::class);
    $contact = Contact::factory()->create();

    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBe(SkipReason::NoConsent);

    answerFrom($contact, ConsentStatus::Granted, at: CarbonImmutable::now()->subDay());
    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBeNull()
        ->and($rules->skipReason($contact, MessageChannel::Sms, MessagePurpose::Marketing))->toBe(SkipReason::NoConsent);

    answerFrom($contact, ConsentStatus::Withdrawn, ConsentChannel::Any);
    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBe(SkipReason::Refused);
});

it('counts a yes for all channels, and a later no on one channel', function () {
    $rules = app(SendingRules::class);
    $contact = Contact::factory()->create();
    answerFrom($contact, ConsentStatus::Granted, ConsentChannel::Any, at: CarbonImmutable::now()->subDay());

    expect($rules->skipReason($contact, MessageChannel::Sms, MessagePurpose::Marketing))->toBeNull();

    answerFrom($contact, ConsentStatus::Denied, ConsentChannel::Sms);

    expect($rules->skipReason($contact, MessageChannel::Sms, MessagePurpose::Marketing))->toBe(SkipReason::Refused)
        ->and($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBeNull();
});

it('sends service messages unless the person refused contact', function () {
    $rules = app(SendingRules::class);
    $contact = Contact::factory()->create();
    answerFrom($contact, ConsentStatus::Withdrawn, ConsentChannel::Any, ConsentPurpose::Marketing);

    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Service))->toBeNull();

    answerFrom($contact, ConsentStatus::Withdrawn, ConsentChannel::Email, ConsentPurpose::LeadContact);

    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Service))->toBe(SkipReason::Refused);
});

it('skips people without an address for the channel', function () {
    $rules = app(SendingRules::class);
    $contact = Contact::factory()->withoutMobile()->create();
    answerFrom($contact, ConsentStatus::Granted, ConsentChannel::Any);

    expect($rules->skipReason($contact, MessageChannel::Sms, MessagePurpose::Marketing))->toBe(SkipReason::NoAddress)
        ->and($rules->skipReason($contact, MessageChannel::WhatsApp, MessagePurpose::Service))->toBe(SkipReason::NoAddress)
        ->and($rules->address($contact, MessageChannel::Email))->toBe($contact->email);
});

it('never emails a suppressed address: one that bounced gets nothing, a spam complaint stops marketing', function () {
    $rules = app(SendingRules::class);
    $contact = Contact::factory()->withEmail('Asha@Example.com')->create();
    answerFrom($contact, ConsentStatus::Granted, ConsentChannel::Any);
    $suppression = EmailSuppression::factory()->forEmail('asha@example.com')->create(['reason' => SuppressionReason::HardBounce]);

    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBe(SkipReason::Suppressed)
        ->and($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Service))->toBe(SkipReason::Suppressed)
        ->and($rules->skipReason($contact, MessageChannel::Sms, MessagePurpose::Marketing))->toBeNull();

    $suppression->update(['reason' => SuppressionReason::Complaint]);

    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBe(SkipReason::Suppressed)
        ->and($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Service))->toBeNull();

    $suppression->update(['lifted_at' => now()]);

    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBeNull();
});

it('stops marketing on a channel after the weekly limit', function () {
    config(['fynnhub.marketing.weekly_cap' => 2]);
    $rules = app(SendingRules::class);
    $contact = Contact::factory()->create();
    answerFrom($contact, ConsentStatus::Granted, ConsentChannel::Any);

    sentMarketingTo($contact, 1, CarbonImmutable::now()->subDays(8));
    sentMarketingTo($contact, 1, CarbonImmutable::now()->subDays(6));
    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBeNull();

    sentMarketingTo($contact, 1, CarbonImmutable::now()->subHour());
    $latest = MarketingMessage::query()->latest('id')->first();

    expect($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing))->toBe(SkipReason::FrequencyCap)
        ->and($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Marketing, $latest->id))->toBeNull()
        ->and($rules->skipReason($contact, MessageChannel::Email, MessagePurpose::Service))->toBeNull();
});

it('keeps SMS and WhatsApp to the daytime in the organization\'s timezone', function (string $localNow, ?string $expectedLocal) {
    $rules = app(SendingRules::class);
    $now = CarbonImmutable::parse($localNow, 'Asia/Kolkata')->utc();

    $earliest = $rules->earliestSend(MessageChannel::Sms, $now);

    expect($earliest->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))->toBe($expectedLocal ?? $now->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'))
        ->and($rules->earliestSend(MessageChannel::Email, $now)->equalTo($now))->toBeTrue();
})->with([
    'morning' => ['2026-12-15 09:00', null],
    'evening' => ['2026-12-15 20:59', null],
    'night' => ['2026-12-15 21:00', '2026-12-16 09:00'],
    'early morning' => ['2026-12-15 06:30', '2026-12-15 09:00'],
]);
