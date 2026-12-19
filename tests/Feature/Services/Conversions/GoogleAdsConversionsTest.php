<?php

use App\Enums\AlertSeverity;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
use App\Enums\ConversionResult;
use App\Enums\ConversionStage;
use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\Integration;
use App\Enums\LeadChannel;
use App\Enums\StatusHistoryKind;
use App\Models\Alert;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\ConversionDestination;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadLmsState;
use App\Models\LeadStatusChange;
use App\Models\LeadSubmission;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Conversions\GoogleAdsConversionsSender;
use App\Services\Leads\LeadTimeline;
use App\Services\Outbound\DeliveryProcessor;
use App\Services\Outbound\OutboundDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.google.client_id' => '1234567890-fli.apps.googleusercontent.com',
        'fynnhub.google.client_secret' => 'GOCSPX-test-client-secret',
    ]);
    $this->connection = GoogleConnection::factory()->create(['google_email' => 'agency.ads@gmail.com', 'access_token' => 'ya29.current']);
    $this->destination = ConversionDestination::factory()->googleAds()->create([
        'account_id' => '1234567890',
        'google_connection_id' => $this->connection->id,
    ]);
});

/**
 * A website lead whose person agreed to sharing with ad platforms.
 *
 * @param  array<string, string>  $clickIds
 */
function adsLead(array $clickIds = ['gclid' => 'Cj0KCQiA_ads_click_123'], string $email = 'Asha.Mehta+loans@Gmail.com'): Lead
{
    $contact = Contact::factory()->withMobile('9876543210')->withEmail($email)->create(['name' => 'Asha Mehta']);
    $lead = Lead::factory()->create(['contact_id' => $contact->id, 'channel' => LeadChannel::Website, 'received_at' => now()->subHour()]);
    $submission = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id]);
    LeadAttribution::query()->create(['lead_submission_id' => $submission->id, 'lead_id' => $lead->id, 'click_ids' => $clickIds === [] ? null : $clickIds]);
    ConsentRecord::factory()->create(['contact_id' => $contact->id, 'lead_id' => $lead->id, 'purpose' => ConsentPurpose::AdMeasurement, 'channel' => ConsentChannel::Any, 'status' => ConsentStatus::Granted, 'captured_at' => now()->subHour()]);

    return $lead;
}

/**
 * Record a sales stage from the LMS, which reports it to Google Ads.
 */
function reachAdsStage(Lead $lead, ConversionStage $stage): void
{
    app(LeadTimeline::class)->record($lead, StatusHistoryKind::Lms, $stage->getLabel(), null, $stage->value);
}

/**
 * Answer every Data Manager request with a fixture.
 *
 * @param  array<string, string>  $replace
 */
function dataManagerAnswers(string $fixture = 'data_manager_ingested', int $status = 200, array $replace = ['REQUEST_ID' => 'a1b2c3d4-request']): void
{
    Http::fake(['datamanager.googleapis.com/*' => Http::response(jsonFixture('conversions/'.$fixture, $replace), $status)]);
}

it('sends a lead\'s qualified stage to its Google Ads conversion action with the click ID and hashed contact details', function () {
    dataManagerAnswers();
    $lead = adsLead();

    reachAdsStage($lead, ConversionStage::Qualified);

    $delivery = OutboundDelivery::query()->sole();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://datamanager.googleapis.com/v1/events:ingest'
        && $request->header('Authorization') === ['Bearer ya29.current']
        && $request->data() === [
            'destinations' => [[
                'operatingAccount' => ['accountType' => 'GOOGLE_ADS', 'accountId' => '1234567890'],
                'productDestinationId' => '6543210001',
            ]],
            'events' => [[
                'transactionId' => $delivery->uuid,
                'eventTimestamp' => '2026-12-17T05:30:00Z',
                'eventSource' => 'WEB',
                'adIdentifiers' => ['gclid' => 'Cj0KCQiA_ads_click_123'],
                'userData' => ['userIdentifiers' => [
                    ['emailAddress' => hash('sha256', 'ashamehta@gmail.com')],
                    ['phoneNumber' => hash('sha256', '+919876543210')],
                ]],
            ]],
            'consent' => ['adUserData' => 'CONSENT_GRANTED', 'adPersonalization' => 'CONSENT_DENIED'],
            'encoding' => 'HEX',
        ]);
    expect($delivery)
        ->target->toBe(DeliveryTarget::GoogleAdsConversions)
        ->status->toBe(DeliveryStatus::Delivered)
        ->remote_id->toBe('a1b2c3d4-request')
        ->result->toBe(ConversionResult::Waiting)
        ->result_detail->toBeNull()
        ->and($delivery->result_check_at->equalTo(now()->addMinutes(30)))->toBeTrue()
        ->and(HttpCallLog::query()->sole())->integration->toBe(Integration::Google)->operation->toBe('datamanager_ingest');
});

it('signs in through the manager account when the destination names one', function () {
    $this->destination->update(['login_account_id' => '9876543210']);
    dataManagerAnswers();

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    Http::assertSent(fn (Request $request): bool => $request['destinations'][0]['loginAccount'] === ['accountType' => 'GOOGLE_ADS', 'accountId' => '9876543210']);
});

it('matches a lead without a click ID by its hashed email and mobile alone', function () {
    dataManagerAnswers();

    reachAdsStage(adsLead([], 'asha.mehta@example.com'), ConversionStage::Qualified);

    Http::assertSent(fn (Request $request): bool => ! isset($request['events'][0]['adIdentifiers'])
        && $request['events'][0]['userData']['userIdentifiers'][0] === ['emailAddress' => hash('sha256', 'asha.mehta@example.com')]);
    expect(OutboundDelivery::query()->sole()->status)->toBe(DeliveryStatus::Delivered);
});

it('reports the earlier stages too, each to its own conversion action, with amounts only when chosen', function () {
    $this->destination->update(['send_values' => true]);
    dataManagerAnswers();
    $lead = adsLead(['gbraid' => 'GbRaId_from_ios_app_1', 'wbraid' => 'WbRaId_from_ios_web_1', 'fbclid' => 'IwAR2xYz0123456789abc']);
    LeadLmsState::query()->create(['lead_id' => $lead->id, 'approved_amount' => 2500000]);

    reachAdsStage($lead, ConversionStage::Approved);

    $sent = Http::recorded()->map(fn (array $call): array => [
        $call[0]['destinations'][0]['productDestinationId'],
        $call[0]['events'][0]['adIdentifiers'],
        $call[0]['events'][0]['conversionValue'] ?? null,
        $call[0]['events'][0]['currency'] ?? null,
    ])->all();
    expect($sent)->toBe([
        ['6543210001', ['gbraid' => 'GbRaId_from_ios_app_1', 'wbraid' => 'WbRaId_from_ios_web_1'], null, null],
        ['6543210002', ['gbraid' => 'GbRaId_from_ios_app_1', 'wbraid' => 'WbRaId_from_ios_web_1'], 2500000.0, 'INR'],
    ]);
});

it('reads each Data Manager answer: accepted, refused, worth retrying, or no access', function (int $status, string $fixture, array $replace, DeliveryStatus $outcome, ?string $error) {
    dataManagerAnswers($fixture, $status, $replace);

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    expect(OutboundDelivery::query()->sole())
        ->status->toBe($outcome)
        ->last_error->toBe($error)
        ->result->toBe($outcome === DeliveryStatus::Delivered ? ConversionResult::Waiting : null);
})->with([
    'accepted' => [200, 'data_manager_ingested', ['REQUEST_ID' => 'a1b2c3d4-request'], DeliveryStatus::Delivered, null],
    'an invalid field' => [400, 'data_manager_error', ['CODE' => '400', 'STATUS' => 'INVALID_ARGUMENT', 'MESSAGE' => 'Request contains an invalid argument.', 'FIELD' => 'destinations[0].product_destination_id', 'DESCRIPTION' => 'Conversion action not found.'], DeliveryStatus::Rejected, 'Google Ads refused the conversion (400): Request contains an invalid argument. (destinations[0].product_destination_id: Conversion action not found.)'],
    'no access to the account' => [403, 'data_manager_error', ['CODE' => '403', 'STATUS' => 'PERMISSION_DENIED', 'MESSAGE' => 'The caller does not have permission', 'FIELD' => 'destinations[0].operating_account', 'DESCRIPTION' => 'No access.'], DeliveryStatus::Failed, 'Google refused access to Google Ads 123-456-7890 (The caller does not have permission (destinations[0].operating_account: No access.)). The Google account agency.ads@gmail.com needs access to it, or a manager account to sign in through.'],
    'over the quota' => [429, 'data_manager_error', ['CODE' => '429', 'STATUS' => 'RESOURCE_EXHAUSTED', 'MESSAGE' => 'Quota exceeded.', 'FIELD' => 'events', 'DESCRIPTION' => 'Too many requests.'], DeliveryStatus::Retrying, 'Google Ads did not take the conversion yet (429): Quota exceeded. (events: Too many requests.)'],
    'a server error' => [503, 'data_manager_error', ['CODE' => '503', 'STATUS' => 'UNAVAILABLE', 'MESSAGE' => 'The service is currently unavailable.', 'FIELD' => 'events', 'DESCRIPTION' => 'Try again.'], DeliveryStatus::Retrying, 'Google Ads did not take the conversion yet (503): The service is currently unavailable. (events: Try again.)'],
]);

it('keeps the result as not known when Google names no request ID it could be looked up with', function (array $answer) {
    Http::fake(['datamanager.googleapis.com/*' => Http::response($answer)]);

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Delivered)
        ->remote_id->toBeNull()
        ->result->toBe(ConversionResult::Unknown)
        ->result_check_at->toBeNull()
        ->result_detail->toBe('Google took the conversion without naming a request ID, so its result cannot be looked up.');
})->with([
    'none' => [[]],
    'one longer than FLI keeps' => [['requestId' => str_repeat('a', 192)]],
]);

it('sends a conversion Google refused again under the same ID, and awaits its result anew', function () {
    dataManagerAnswers(replace: ['REQUEST_ID' => 'second-request']);
    reachAdsStage(adsLead(), ConversionStage::Qualified);
    $delivery = OutboundDelivery::query()->sole();
    $delivery->forceFill(['remote_id' => 'first-request', 'result' => ConversionResult::Refused, 'result_detail' => 'Google refused it.', 'result_checks' => 3, 'result_check_at' => null, 'result_at' => now()])->save();
    $this->travel(20)->minutes();

    app(DeliveryProcessor::class)->retryNow($delivery, User::factory()->create());

    expect($delivery->fresh())->status->toBe(DeliveryStatus::Retrying)->result->toBeNull()->result_detail->toBeNull()->result_at->toBeNull()->result_checks->toBe(0);

    app(DeliveryProcessor::class)->process($delivery->id);

    expect(Http::recorded()->map(fn (array $call): string => $call[0]['events'][0]['transactionId'])->all())->toBe([$delivery->uuid, $delivery->uuid])
        ->and($delivery->fresh())->remote_id->toBe('second-request')->result->toBe(ConversionResult::Waiting)
        ->and($delivery->fresh()->result_check_at->equalTo(now()->addMinutes(30)))->toBeTrue();
});

it('renews the access token on the next attempt after Google refuses it', function () {
    dataManagerAnswers('data_manager_error', 401, ['CODE' => '401', 'STATUS' => 'UNAUTHENTICATED', 'MESSAGE' => 'Request had invalid authentication credentials.', 'FIELD' => 'access_token', 'DESCRIPTION' => 'Invalid.']);

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    expect(OutboundDelivery::query()->sole()->status)->toBe(DeliveryStatus::Retrying)
        ->and($this->connection->fresh()->access_token_expires_at)->toBeNull();
});

it('tries again later when Google cannot be reached', function () {
    Http::fake(['datamanager.googleapis.com/*' => fn () => throw new ConnectionException('Connection timed out')]);

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    expect(OutboundDelivery::query()->sole()->status)->toBe(DeliveryStatus::Retrying);
});

it('renews an access token that has run out before sending', function () {
    $this->connection->update(['access_token_expires_at' => now()->subMinute()]);
    Http::fake([
        'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.renewed', 'expires_in' => 3599]),
        'datamanager.googleapis.com/*' => Http::response(jsonFixture('conversions/data_manager_ingested', ['REQUEST_ID' => 'r-1'])),
    ]);

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://datamanager.googleapis.com/') && $request->header('Authorization') === ['Bearer ya29.renewed']);
    expect(OutboundDelivery::query()->sole()->status)->toBe(DeliveryStatus::Delivered);
});

it('fails without sending when Google no longer accepts the account, and raises its alert', function () {
    $this->connection->update(['access_token_expires_at' => now()->subMinute()]);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://datamanager.googleapis.com/'));
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Failed)
        ->last_error->toBe('Not sent: Google no longer accepts the sign-in of agency.ads@gmail.com. Connect it again under Integrations → Google accounts.')
        ->and(Alert::query()->where('key', 'google.token_invalid.'.$this->connection->id)->sole()->severity)->toBe(AlertSeverity::Critical)
        ->and(Alert::query()->where('key', 'conversions.failed.'.$this->destination->id)->sole()->integration)->toBe(Integration::Google);
});

it('fails without sending through a disconnected Google account', function () {
    $this->connection->update(['is_active' => false]);
    Http::fake();

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    Http::assertNothingSent();
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Failed)
        ->last_error->toBe('Not sent: The Google account agency.ads@gmail.com is disconnected. Connect it again under Integrations → Google accounts.');
});

it('fails without sending through a Google account that has not given FLI Google Ads access', function () {
    $this->connection->update(['scopes' => ['openid', GoogleConnection::AnalyticsScope]]);
    Http::fake();

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    Http::assertNothingSent();
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Failed)
        ->last_error->toBe('Not sent: The Google account agency.ads@gmail.com has not given FLI access to Google Ads conversions. Connect it again under Integrations → Google accounts and leave that box ticked.');
});

it('does not send a lead Google Ads could not match: no click ID, email or mobile', function () {
    Http::fake();
    $lead = adsLead([]);
    $lead->contact->forceFill(['email' => null, 'email_hash' => null, 'mobile' => null, 'mobile_hash' => null, 'mobile_last4' => null])->save();

    reachAdsStage($lead, ConversionStage::Qualified);

    Http::assertNothingSent();
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Rejected)
        ->last_error->toBe('Not sent: Google Ads needs a Google click ID or the person\'s email or mobile.');
});

it('fails without sending when no Google account is chosen for the destination', function () {
    $this->destination->update(['google_connection_id' => null]);
    Http::fake();

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    Http::assertNothingSent();
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Failed)
        ->last_error->toBe('Not sent: no Google account is chosen for Google Ads 123-456-7890.');
});

it('tries again later when Google cannot renew access for now', function () {
    $this->connection->update(['access_token_expires_at' => now()->subMinute()]);
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'internal_failure'], 503)]);

    reachAdsStage(adsLead(), ConversionStage::Qualified);

    Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://datamanager.googleapis.com/'));
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Retrying)
        ->last_error->toBe('Google could not renew access for agency.ads@gmail.com: internal_failure')
        ->and($this->connection->fresh()->is_active)->toBeTrue();
});

it('sends the time a stage was reached in UTC, whatever time zone it was recorded in', function () {
    dataManagerAnswers();

    app(LeadTimeline::class)->record(adsLead(), StatusHistoryKind::Lms, 'Qualified', null, 'qualified', occurredAt: CarbonImmutable::parse('2026-12-17 10:00', 'Asia/Kolkata'));

    Http::assertSent(fn (Request $request): bool => $request['events'][0]['eventTimestamp'] === '2026-12-17T04:30:00Z');
    expect(LeadStatusChange::query()->where('to_value', 'qualified')->sole()->occurred_at->toIso8601String())->toBe('2026-12-17T04:30:00+00:00');
});

it('reports a stage reached up to 90 days back, as Google Ads takes clicks that old', function (int $daysAgo, DeliveryStatus $outcome) {
    dataManagerAnswers();

    app(LeadTimeline::class)->record(adsLead(), StatusHistoryKind::Lms, 'Qualified', null, 'qualified', occurredAt: now()->subDays($daysAgo));

    expect(OutboundDelivery::query()->sole()->status)->toBe($outcome);
})->with([
    '60 days back' => [60, DeliveryStatus::Delivered],
    '91 days back' => [91, DeliveryStatus::Rejected],
]);

it('never dates a conversion after the moment it is sent', function () {
    dataManagerAnswers();
    $lead = adsLead();

    app(LeadTimeline::class)->record($lead, StatusHistoryKind::Lms, 'Qualified', null, 'qualified', occurredAt: now()->addMinutes(10));

    Http::assertSent(fn (Request $request): bool => $request['events'][0]['eventTimestamp'] === '2026-12-17T05:30:00Z');
});

it('names where the lead came from as Google\'s event sources do', function (?string $channel, string $source) {
    expect(GoogleAdsConversionsSender::eventSource($channel))->toBe($source);
})->with([
    'the website' => ['website', 'WEB'],
    'a Google Ads lead form' => ['google_ads', 'WEB'],
    'a partner' => ['partner_api', 'WEB'],
    'a phone call' => ['phone', 'PHONE'],
    'WhatsApp' => ['whatsapp', 'MESSAGE'],
    'a walk-in' => ['walk_in', 'IN_STORE'],
    'an import' => ['manual_import', 'OTHER'],
    'unknown' => [null, 'OTHER'],
]);

it('counts Google Ads as connected only while a client reports to it', function () {
    expect(app(OutboundDispatcher::class)->isEnabled(DeliveryTarget::GoogleAdsConversions))->toBeTrue();

    $this->destination->update(['is_active' => false]);

    expect(app(OutboundDispatcher::class)->isEnabled(DeliveryTarget::GoogleAdsConversions))->toBeFalse();
});
