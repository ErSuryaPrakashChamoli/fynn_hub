<?php

use App\Enums\ApiClientKind;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentSource;
use App\Enums\ConsentStatus;
use App\Enums\ReviewStatus;
use App\Models\ConsentRecord;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadSource;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $this->dsa = LeadSource::findByCode('dsa');
    $this->dsa->update(['is_active' => true]);
    $this->partner = issueApiClient(ApiClientKind::Partner, $this->dsa);
});

it('creates a lead in the canonical partner format, attributed to the key\'s source', function () {
    $response = signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'), ['Idempotency-Key' => 'DSA-2026-000042']);

    $response->assertCreated()->assertJson(['success' => true, 'duplicate' => false, 'distribution_status' => 'pending']);

    expect(Lead::query()->sole())
        ->lead_source_id->toBe($this->dsa->id)
        ->customer_name->toBe('Vikram Singh')
        ->pincode->toBe('302001')
        ->extra->toMatchArray(['consent_given' => true])
        ->and(Lead::query()->sole()->product->code)->toBe('home_loan');
});

it('records the partner\'s consent statement with its wording and time', function () {
    signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertCreated();

    expect(ConsentRecord::query()->sole())
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::PartnerApi)
        ->wording->toBe('I agree to be contacted about loan offers.')
        ->captured_at->toIso8601String()->toBe('2026-12-04T03:29:00+00:00');
});

it('records the customer\'s separate answer to marketing', function (bool $marketing, ConsentStatus $status) {
    $payload = jsonFixture('partner/lead');
    $payload['consent'] += ['marketing' => $marketing, 'marketing_text' => 'Send me offers and news.'];

    signedRequest($this->partner, 'POST', '/api/v1/leads', $payload)->assertCreated();

    expect(ConsentRecord::query()->where('purpose', ConsentPurpose::Marketing)->sole())
        ->status->toBe($status)
        ->wording->toBe('Send me offers and news.')
        ->captured_at->toIso8601String()->toBe('2026-12-04T03:29:00+00:00')
        ->and(ConsentRecord::query()->where('purpose', ConsentPurpose::LeadContact)->sole()->status)->toBe(ConsentStatus::Granted)
        ->and(Lead::query()->sole()->distribution_reason)->not->toBe('no_consent');
})->with([
    'yes' => [true, ConsentStatus::Granted],
    'no' => [false, ConsentStatus::Denied],
]);

it('refuses a marketing answer that is not yes or no', function () {
    $payload = jsonFixture('partner/lead');
    $payload['consent']['marketing'] = 'maybe';

    signedRequest($this->partner, 'POST', '/api/v1/leads', $payload)->assertUnprocessable()->assertJsonValidationErrors(['consent.marketing']);
});

it('keeps a lead out of the LMS when the partner says the customer did not consent', function () {
    $payload = jsonFixture('partner/lead');
    $payload['consent']['given'] = false;

    signedRequest($this->partner, 'POST', '/api/v1/leads', $payload)
        ->assertCreated()
        ->assertJson(['distribution_status' => 'not_distributable']);

    expect(Lead::query()->sole())
        ->distribution_reason->toBe('no_consent')
        ->review_status->toBe(ReviewStatus::Pending);
});

it('answers the same external ID sent again with the existing lead', function () {
    $first = signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'), ['Idempotency-Key' => 'a']);
    $again = signedRequest($this->partner, 'POST', '/api/v1/leads', jsonFixture('partner/lead'), ['Idempotency-Key' => 'b']);

    $again->assertOk()->assertJson(['duplicate' => true, 'reference' => $first->json('reference')]);
    expect(Lead::query()->count())->toBe(1)
        ->and(Lead::query()->sole()->submissions_count)->toBe(1);
});

it('rejects partner leads without a valid Indian mobile number', function () {
    $payload = jsonFixture('partner/lead');
    $payload['customer']['mobile'] = '5551234';

    signedRequest($this->partner, 'POST', '/api/v1/leads', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['customer.mobile']);
});

it('refuses a partner key that is not linked to a source', function () {
    $unlinked = issueApiClient(ApiClientKind::Partner);

    signedRequest($unlinked, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertForbidden();
});

it('refuses a website key on the partner endpoint', function () {
    $website = issueApiClient(ApiClientKind::Website, LeadSource::findByCode(LeadSource::Website));

    signedRequest($website, 'POST', '/api/v1/leads', jsonFixture('partner/lead'))->assertForbidden();
});

it('records the customer\'s answer to sharing with ad platforms, and keeps only well-formed click identifiers', function () {
    $payload = jsonFixture('partner/lead');
    $payload['consent'] += ['ad_measurement' => true, 'ad_measurement_text' => 'Share my application progress with Google and Meta to measure ads.'];
    $payload['attribution'] += [
        'gclid' => 'Cj0KCQiA1234567890abcdef',
        'wbraid' => 'not a click id!',
        'fbp' => 'fb.1.1765960000000.1234567890',
        'ga_client_id' => 'GA1.1.1234567890.1765960000',
    ];

    signedRequest($this->partner, 'POST', '/api/v1/leads', $payload)->assertCreated();

    expect(ConsentRecord::query()->where('purpose', ConsentPurpose::AdMeasurement)->sole())
        ->status->toBe(ConsentStatus::Granted)
        ->source->toBe(ConsentSource::PartnerApi)
        ->wording->toBe('Share my application progress with Google and Meta to measure ads.')
        ->and(LeadAttribution::query()->sole())
        ->utm_campaign->toBe('partner-q4')
        ->click_ids->toBe(['gclid' => 'Cj0KCQiA1234567890abcdef', 'fbp' => 'fb.1.1765960000000.1234567890', 'ga_client_id' => '1234567890.1765960000']);
});

it('reads answers sent as 1 or 0 like true and false', function () {
    $payload = jsonFixture('partner/lead');
    $payload['consent'] = ['given' => '1', 'marketing' => 0, 'ad_measurement' => 1];

    signedRequest($this->partner, 'POST', '/api/v1/leads', $payload)->assertCreated();

    expect(ConsentRecord::query()->orderBy('id')->get()->mapWithKeys(fn (ConsentRecord $record): array => [$record->purpose->value => $record->status])->all())->toBe([
        ConsentPurpose::LeadContact->value => ConsentStatus::Granted,
        ConsentPurpose::Marketing->value => ConsentStatus::Denied,
        ConsentPurpose::AdMeasurement->value => ConsentStatus::Granted,
    ]);
});

it('refuses an answer about ad platforms that is not yes or no', function () {
    $payload = jsonFixture('partner/lead');
    $payload['consent']['ad_measurement'] = 'perhaps';

    signedRequest($this->partner, 'POST', '/api/v1/leads', $payload)->assertUnprocessable()->assertJsonValidationErrors(['consent.ad_measurement']);
});
