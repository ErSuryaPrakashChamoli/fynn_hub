<?php

use App\Enums\ApiClientKind;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\DeliveryStatus;
use App\Enums\DistributionStatus;
use App\Enums\InboundStatus;
use App\Enums\IntegrationProvider;
use App\Jobs\SendOutboundDelivery;
use App\Models\ConsentRecord;
use App\Models\Contact;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadSource;
use App\Models\OutboundDelivery;
use App\Services\Security\ApiClientIssuer;
use App\Services\Security\IssuedCredentials;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

const WEBSITE_LEADS_URI = '/api/v1/website/leads';

beforeEach(function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $this->website = issueApiClient(ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website));
});

function postWebsiteLead(array $payload, array $headers = []): TestResponse
{
    return signedRequest(test()->website, 'POST', WEBSITE_LEADS_URI, $payload, [
        'Idempotency-Key' => $payload['reference'].':'.$payload['event'],
        'X-FynnEdge-Event' => $payload['event'],
        ...$headers,
    ]);
}

it('creates a lead from the website enquiry payload and acknowledges it the way the FynnOn module expects', function () {
    $response = postWebsiteLead(jsonFixture('website/enquiry'));

    $lead = Lead::query()->sole();

    $response->assertCreated()->assertExactJson([
        'success' => true,
        'reference' => $lead->central_lead_id,
        'lead_id' => $lead->central_lead_id,
        'central_lead_id' => $lead->central_lead_id,
        'fynnhub_reference' => $lead->reference,
        'duplicate' => false,
        'distribution_status' => 'pending',
        'replayed' => false,
    ]);

    expect($lead)
        ->customer_name->toBe('Asha Verma')
        ->website_lead_id->toBe('fynnedge:enquiry:01JF4Q8Z3K7M2N5P6R8S9T0V1W')
        ->external_source_id->toBe('fynnedge:enquiry:01JF4Q8Z3K7M2N5P6R8S9T0V1W')
        ->reference->toMatch('/^FH-\d{2}-000001$/')
        ->and($lead->product->code)->toBe('personal_loan')
        ->and((float) $lead->requested_amount)->toBe(500000.0)
        ->and($lead->contact->mobile)->toBe('9876543210')
        ->and($lead->contact->email)->toBe('asha.verma@example.com')
        ->and($lead->firstAttribution->utm_campaign)->toBe('pl-diwali');

    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Pending)
        ->idempotency_key->toBe('fynnhub:'.$lead->central_lead_id.':lead.create');
});

it('stores the website\'s submission time converted from India time to UTC', function () {
    postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    expect(Lead::query()->sole()->source_created_at->toIso8601String())->toBe('2026-12-04T04:45:00+00:00')
        ->and(Lead::query()->sole()->submissions()->sole()->submitted_at->toIso8601String())->toBe('2026-12-04T04:45:00+00:00');
});

it('stores mobile numbers and emails encrypted, findable only through their blind index', function () {
    postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    $row = DB::table('contacts')->sole();

    expect($row->mobile)->not->toContain('9876543210')
        ->and($row->email)->not->toContain('example.com')
        ->and($row->mobile_hash)->toHaveLength(64)
        ->and($row->mobile_last4)->toBe('3210');
});

it('answers a retry with the same Idempotency-Key with the first reply, even though sent_at changed', function () {
    $payload = jsonFixture('website/enquiry');
    $first = postWebsiteLead($payload)->assertCreated();

    $payload['sent_at'] = '2026-12-04T10:20:00+05:30';
    $retry = postWebsiteLead($payload);

    $retry->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJson(['reference' => $first->json('reference'), 'replayed' => true]);

    expect(Lead::query()->count())->toBe(1)
        ->and(InboundMessage::query()->count())->toBe(1);
});

it('answers a reused Idempotency-Key with a different lead as a conflict that names the original lead', function () {
    $payload = jsonFixture('website/enquiry');
    $first = postWebsiteLead($payload)->assertCreated();

    $payload['contact']['name'] = 'Someone Else';

    postWebsiteLead($payload)
        ->assertConflict()
        ->assertJson(['duplicate' => true, 'reference' => $first->json('reference')]);

    expect(Lead::query()->count())->toBe(1);
});

it('links a repeat from the same person for the same product to the open lead', function () {
    $first = postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    $repeat = jsonFixture('website/enquiry');
    $repeat['reference'] = 'fynnedge:enquiry:SECOND';
    $repeat['contact']['mobile'] = '09876543210';

    postWebsiteLead($repeat)
        ->assertOk()
        ->assertJson(['duplicate' => true, 'reference' => $first->json('reference')]);

    $lead = Lead::query()->sole();

    expect($lead->submissions_count)->toBe(2)
        ->and($lead->submissions()->where('is_duplicate', true)->count())->toBe(1)
        ->and(OutboundDelivery::query()->count())->toBe(1);
});

it('creates a new lead when the same person returns after the duplicate window', function () {
    postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    $this->travel(config('fynnhub.intake.duplicate_window_hours') + 1)->hours();

    $later = jsonFixture('website/enquiry');
    $later['reference'] = 'fynnedge:enquiry:LATER';

    postWebsiteLead($later)->assertCreated();

    expect(Lead::query()->count())->toBe(2)
        ->and(Contact::query()->count())->toBe(1);
});

it('attaches a reopened website lead to the lead it came from, however old', function () {
    $first = postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    $this->travel(90)->days();

    $reopened = jsonFixture('website/enquiry');
    $reopened['event'] = 'lead.reopened';

    postWebsiteLead($reopened)->assertOk()->assertJson(['duplicate' => true, 'reference' => $first->json('reference')]);

    expect(Lead::query()->count())->toBe(1);
});

it('records OTP verifications without sending them to the LMS', function () {
    postWebsiteLead(jsonFixture('website/otp_verification'))->assertCreated()->assertJson(['distribution_status' => 'not_distributable']);

    expect(Lead::query()->sole())
        ->distribution_status->toBe(DistributionStatus::NotDistributable)
        ->distribution_reason->toBe('form_type_not_distributed')
        ->and(OutboundDelivery::query()->count())->toBe(0);
});

it('keeps a lead with an unusable mobile number instead of rejecting it, and does not send it to the LMS', function () {
    $payload = jsonFixture('website/enquiry');
    $payload['contact']['mobile'] = '12345';

    postWebsiteLead($payload)->assertCreated();

    expect(Lead::query()->sole())
        ->distribution_status->toBe(DistributionStatus::NotDistributable)
        ->distribution_reason->toBe('no_valid_mobile')
        ->extra->toMatchArray(['mobile_invalid' => true]);
});

it('maps products without an LMS code to "other" and leads without a product to "unspecified"', function () {
    postWebsiteLead(jsonFixture('website/credit_score_check'))->assertCreated();
    postWebsiteLead(jsonFixture('website/loan_application'))->assertCreated();

    expect(Lead::query()->where('website_lead_id', 'like', '%credit_score_check%')->sole()->product->code)->toBe('unspecified')
        ->and(Lead::query()->where('website_lead_id', 'like', '%loan_application%')->sole()->product->lms_code)->toBe('lap');
});

it('rejects a structurally invalid payload with 422 and keeps the request in the inbox', function () {
    $payload = jsonFixture('website/enquiry');
    unset($payload['reference']);
    $payload['schema_version'] = '2';

    signedRequest($this->website, 'POST', WEBSITE_LEADS_URI, $payload, ['Idempotency-Key' => 'bad-1'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['reference', 'schema_version']);

    expect(InboundMessage::query()->sole()->status)->toBe(InboundStatus::Rejected)
        ->and(Lead::query()->count())->toBe(0);
});

it('rejects requests without a valid key, signature or fresh timestamp', function (Closure $send, int $status) {
    $send(jsonFixture('website/enquiry'))->assertStatus($status)->assertJson(['success' => false]);

    expect(Lead::query()->count())->toBe(0);
})->with([
    'no key' => [fn (array $payload) => test()->postJson(WEBSITE_LEADS_URI, $payload), 401],
    'unknown key' => [fn (array $payload) => test()->withToken('fh_unknown')->postJson(WEBSITE_LEADS_URI, $payload), 401],
    'missing signature' => [fn (array $payload) => signedRequest(test()->website, 'POST', WEBSITE_LEADS_URI, $payload, sign: false), 401],
    'forged signature' => [fn (array $payload) => signedRequest(test()->website, 'POST', WEBSITE_LEADS_URI, $payload, ['X-FynnEdge-Signature' => 'sha256='.str_repeat('0', 64)]), 401],
    'stale timestamp' => [fn (array $payload) => signedRequest(test()->website, 'POST', WEBSITE_LEADS_URI, $payload, timestamp: now()->subMinutes(10)->getTimestamp()), 401],
]);

it('rejects a revoked key', function () {
    $this->website->client->forceFill(['revoked_at' => now()])->save();

    postWebsiteLead(jsonFixture('website/enquiry'))->assertUnauthorized();
});

it('accepts unsigned requests only from a client allowed to send them', function () {
    $unsigned = issueApiClient(ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website), requireSignature: false);

    signedRequest($unsigned, 'POST', WEBSITE_LEADS_URI, jsonFixture('website/enquiry'), sign: false)->assertCreated();
});

it('accepts the previous signing secret during rotation', function () {
    $previousSecret = $this->website->plainSecret;
    app(ApiClientIssuer::class)->rotateSecret($this->website->client);

    postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    $this->travel(8)->days();
    $later = jsonFixture('website/enquiry');
    $later['reference'] = 'fynnedge:enquiry:AFTER-GRACE';

    signedRequest(new IssuedCredentials($this->website->client, $this->website->plainKey, $previousSecret), 'POST', WEBSITE_LEADS_URI, $later)->assertUnauthorized();
});

it('refuses partner keys and requests from outside the allow-list', function () {
    $partner = issueApiClient(ApiClientKind::Partner, LeadSource::findByCode(LeadSource::PartnerApi));
    signedRequest($partner, 'POST', WEBSITE_LEADS_URI, jsonFixture('website/enquiry'))->assertForbidden();

    $restricted = issueApiClient(ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website), allowedIps: ['10.0.0.0/8']);
    signedRequest($restricted, 'POST', WEBSITE_LEADS_URI, jsonFixture('website/enquiry'))->assertForbidden();
});

it('answers 503 while the website source is paused, so the website retries later', function () {
    LeadSource::findByCode(LeadSource::Website)->update(['is_active' => false]);

    postWebsiteLead(jsonFixture('website/enquiry'))->assertServiceUnavailable()->assertHeader('Retry-After', '300');

    expect(InboundMessage::query()->sole()->status)->toBe(InboundStatus::Held)
        ->and(Lead::query()->count())->toBe(0);
});

it('starts delivery to the LMS straight away when the LMS integration is on', function () {
    Queue::fake();
    connectLms(IntegrationProvider::Simulated);

    postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    Queue::assertPushedOn('lms-outbound', SendOutboundDelivery::class);
});

it('leaves deliveries waiting in the outbox while the LMS integration is off', function () {
    Queue::fake();

    postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    Queue::assertNothingPushed();
    expect(OutboundDelivery::query()->sole()->status)->toBe(DeliveryStatus::Pending);
});

it('records the website\'s answer about ad platforms and reads click identifiers from the landing page', function () {
    $payload = jsonFixture('website/enquiry');
    $payload['attribution']['page_url'] = 'https://www.fynnedge.com/personal-loan?utm_source=google&gclid=Cj0KCQiA_landing_123&fbclid=IwAR2_landing_456';
    $payload['attribution']['ga_client_id'] = '1234567890.1765960000';
    $payload['consent'] = ['ad_measurement' => false, 'ad_measurement_text' => 'Share my progress with ad platforms.', 'captured_at' => '2026-12-17T09:00:00+05:30'];

    postWebsiteLead($payload)->assertCreated();

    expect(ConsentRecord::query()->sole())
        ->purpose->toBe(ConsentPurpose::AdMeasurement)
        ->status->toBe(ConsentStatus::Denied)
        ->source->toBe(ConsentSource::Website)
        ->wording->toBe('Share my progress with ad platforms.')
        ->captured_at->toIso8601String()->toBe('2026-12-17T03:30:00+00:00')
        ->and(LeadAttribution::query()->sole()->click_ids)->toBe([
            'ga_client_id' => '1234567890.1765960000',
            'gclid' => 'Cj0KCQiA_landing_123',
            'fbclid' => 'IwAR2_landing_456',
        ]);
});

it('reads an answer about ad platforms sent as 1 or 0', function (int|string $sent, ConsentStatus $recorded) {
    $payload = jsonFixture('website/enquiry');
    $payload['consent'] = ['ad_measurement' => $sent];

    postWebsiteLead($payload)->assertCreated();

    expect(ConsentRecord::query()->sole()->status)->toBe($recorded);
})->with([
    'the number 1' => [1, ConsentStatus::Granted],
    'the text "0"' => ['0', ConsentStatus::Denied],
]);

it('records no consent when the website sends no answer about ad platforms', function () {
    postWebsiteLead(jsonFixture('website/enquiry'))->assertCreated();

    expect(ConsentRecord::query()->count())->toBe(0)
        ->and(LeadAttribution::query()->sole()->click_ids)->toBeNull();
});
