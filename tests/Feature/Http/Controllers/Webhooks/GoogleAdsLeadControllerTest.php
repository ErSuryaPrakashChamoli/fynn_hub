<?php

use App\Enums\ApiClientKind;
use App\Enums\InboundChannel;
use App\Enums\InboundStatus;
use App\Enums\LeadChannel;
use App\Models\ApiClient;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadSource;
use App\Models\Organization;
use App\Models\SourceFieldMapping;
use App\Models\User;
use App\Services\Intake\InboundRecorder;
use App\Services\Intake\InboundReplayer;
use App\Services\Security\IssuedCredentials;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\LeadSourceSeeder;
use Database\Seeders\LoanProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
    $this->source = LeadSource::findByCode('google_ads');
    $this->source->update(['is_active' => true]);
    $this->google = issueApiClient(ApiClientKind::GoogleAds, $this->source);
});

/**
 * A Google Ads lead as the webhook delivers it, signed with the client's key.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function googleLead(IssuedCredentials $client, array $overrides = [], string $leadId = 'TeSter-123-lead-0001'): array
{
    return [...jsonFixture('google/lead', ['LEAD_ID' => $leadId, 'KEY' => (string) $client->plainKey]), ...$overrides];
}

/**
 * @param  array<string, mixed>|string  $payload
 */
function postGoogleLead(array|string $payload): TestResponse
{
    $body = is_string($payload) ? $payload : json_encode($payload);

    return test()->call('POST', '/api/webhooks/google-ads', [], [], [], ['CONTENT_TYPE' => 'application/json'], $body);
}

it('stores a Google Ads lead from its standard columns and answers 200 with an empty object', function () {
    postGoogleLead(googleLead($this->google))->assertOk()->assertExactJson([]);

    $lead = Lead::query()->sole();

    expect($lead)
        ->lead_source_id->toBe($this->source->id)
        ->channel->toBe(LeadChannel::GoogleAds)
        ->customer_name->toBe('Ananya Rao')
        ->city->toBe('Pune')
        ->pincode->toBe('411001')
        ->requested_amount->toBeNull()
        ->extra->toMatchArray(['gclid' => 'Cj0KCQiA-test-click'])
        ->and($lead->product->code)->toBe('home_loan')
        ->and($lead->contact->mobile)->toBe('9876543210')
        ->and($lead->contact->email)->toBe('ananya.rao@example.com')
        ->and($lead->source_created_at->toIso8601String())->toBe('2026-12-15T04:30:00+00:00');

    expect(LeadAttribution::query()->sole())
        ->platform->toBe('google_ads')
        ->campaign_id->toBe('20000000002')
        ->adset_id->toBeNull()
        ->ad_id->toBe('30000000003')
        ->form_id->toBe('40000000001');

    $message = InboundMessage::query()->sole();

    expect($message)
        ->channel->toBe(InboundChannel::GoogleAdsLead)
        ->external_id->toBe('TeSter-123-lead-0001')
        ->status->toBe(InboundStatus::Processed)
        ->lead_id->toBe($lead->id)
        ->and($message->body)->not->toContain((string) $this->google->plainKey)
        ->and($message->decodedBody())->not->toHaveKey('google_key');
});

it('reads custom questions through the source\'s field mappings, whatever their case', function () {
    SourceFieldMapping::query()->create(['lead_source_id' => $this->source->id, 'external_field' => 'loan_amount_needed', 'target_field' => 'amount']);

    postGoogleLead(googleLead($this->google))->assertOk();

    expect(Lead::query()->sole()->requested_amount)->toEqual(2_500_000);
});

it('uses the work email and phone only when the personal ones are missing', function (array $columns, string $mobile, string $email) {
    postGoogleLead(googleLead($this->google, ['user_column_data' => $columns]))->assertOk();

    expect(Lead::query()->sole()->contact)
        ->mobile->toBe($mobile)
        ->email->toBe($email);
})->with([
    'personal ones present' => [[
        ['column_id' => 'FULL_NAME', 'string_value' => 'Ananya Rao'],
        ['column_id' => 'WORK_EMAIL', 'string_value' => 'ananya@employer.example'],
        ['column_id' => 'WORK_PHONE', 'string_value' => '9123456789'],
        ['column_id' => 'EMAIL', 'string_value' => 'ananya@example.com'],
        ['column_id' => 'PHONE_NUMBER', 'string_value' => '+919876543210'],
    ], '9876543210', 'ananya@example.com'],
    'only work ones' => [[
        ['column_id' => 'FULL_NAME', 'string_value' => 'Ananya Rao'],
        ['column_id' => 'WORK_EMAIL', 'string_value' => 'ananya@employer.example'],
        ['column_id' => 'WORK_PHONE', 'string_value' => '9123456789'],
    ], '9123456789', 'ananya@employer.example'],
]);

it('acknowledges a lead Google delivers twice without storing it twice', function () {
    postGoogleLead(googleLead($this->google))->assertOk();
    postGoogleLead(googleLead($this->google))->assertOk()->assertExactJson([]);

    expect(Lead::query()->count())->toBe(1)
        ->and(InboundMessage::query()->count())->toBe(1);
});

it('accepts a lead whose phone is not an Indian mobile rather than lose it', function () {
    postGoogleLead(googleLead($this->google, ['user_column_data' => [
        ['column_id' => 'FULL_NAME', 'string_value' => 'Test Person'],
        ['column_id' => 'PHONE_NUMBER', 'string_value' => '+16505550123'],
    ]]))->assertOk();

    expect(Lead::query()->sole()->contact->mobile)->toBeNull();
});

it('refuses a missing or wrong key and stores nothing', function (Closure $payload) {
    postGoogleLead($payload($this))->assertUnauthorized()->assertJsonStructure(['message']);

    expect(InboundMessage::query()->count())->toBe(0)
        ->and(Lead::query()->count())->toBe(0);
})->with([
    'no key' => [fn ($test) => googleLead($test->google, ['google_key' => null])],
    'unknown key' => [fn ($test) => googleLead($test->google, ['google_key' => 'fhk_not-a-real-key'])],
    'a partner key' => [fn ($test) => googleLead($test->google, ['google_key' => issueApiClient(ApiClientKind::Partner, $test->source)->plainKey])],
    'a revoked key' => [function ($test) {
        ApiClient::query()->sole()->update(['revoked_at' => now()]);

        return googleLead($test->google);
    }],
]);

it('accepts the key spelled "Google_key", as in some of Google\'s samples', function () {
    $payload = googleLead($this->google);
    $payload['Google_key'] = $payload['google_key'];
    unset($payload['google_key']);

    postGoogleLead($payload)->assertOk();

    expect(Lead::query()->count())->toBe(1);
});

it('refuses keys of a suspended organization', function () {
    $this->organization->update(['status' => 'suspended']);

    postGoogleLead(googleLead($this->google))->assertUnauthorized();
});

it('refuses addresses outside the key\'s allow-list', function () {
    ApiClient::query()->sole()->update(['allowed_ips' => ['203.0.113.10']]);

    postGoogleLead(googleLead($this->google))->assertForbidden();

    expect(InboundMessage::query()->count())->toBe(0);
});

it('refuses a key not linked to a lead source', function () {
    $unlinked = issueApiClient(ApiClientKind::GoogleAds);

    postGoogleLead(googleLead($unlinked))->assertForbidden();

    expect(Lead::query()->count())->toBe(0);
});

it('files the lead under the organization that owns the key', function () {
    $other = Organization::factory()->create();
    $otherClient = TenantContext::run($other, function (): IssuedCredentials {
        $this->seed([LeadSourceSeeder::class, LoanProductSeeder::class]);
        $source = LeadSource::findByCode('google_ads');
        $source->update(['is_active' => true]);

        return issueApiClient(ApiClientKind::GoogleAds, $source);
    });

    postGoogleLead(googleLead($otherClient))->assertOk();

    expect(TenantContext::run($other, fn (): int => Lead::query()->count()))->toBe(1)
        ->and(TenantContext::run($this->organization, fn (): int => Lead::query()->count()))->toBe(0);
});

it('records a test lead with what it could read, without creating a lead', function () {
    postGoogleLead(googleLead($this->google, ['is_test' => true]))->assertOk()->assertExactJson([]);
    postGoogleLead(googleLead($this->google, ['is_test' => true]))->assertOk();

    expect(Lead::query()->count())->toBe(0)
        ->and(InboundMessage::query()->count())->toBe(2)
        ->and(InboundMessage::query()->first())
        ->external_id->toBeNull()
        ->status->toBe(InboundStatus::Processed)
        ->status_reason->toContain('Read: name, mobile, email.');
});

it('rejects a test lead it cannot read, so the problem shows in Google Ads', function () {
    postGoogleLead(googleLead($this->google, ['is_test' => true, 'user_column_data' => 'oops']))
        ->assertStatus(400)
        ->assertJsonStructure(['message']);

    expect(InboundMessage::query()->sole()->status)->toBe(InboundStatus::Rejected);
});

it('refuses a body that is not a lead', function (Closure $body, int $status) {
    postGoogleLead($body($this))->assertStatus($status)->assertJsonStructure(['message']);

    expect(Lead::query()->count())->toBe(0);
})->with([
    'not JSON' => [fn () => 'lead_id=1', 400],
    'a JSON list' => [fn () => '[1,2]', 400],
    'no lead_id' => [fn ($test) => googleLead($test->google, ['lead_id' => null]), 400],
    'too large' => [fn ($test) => googleLead($test->google, ['padding' => str_repeat('x', 70_000)]), 413],
]);

it('refuses an unreadable lead and refuses it again when it is resent', function () {
    postGoogleLead(googleLead($this->google, ['user_column_data' => 'oops']))->assertUnprocessable();
    postGoogleLead(googleLead($this->google, ['user_column_data' => 'oops']))->assertUnprocessable()->assertJsonStructure(['message']);

    expect(InboundMessage::query()->sole()->status)->toBe(InboundStatus::Rejected)
        ->and(Lead::query()->count())->toBe(0);
});

it('asks Google to retry while the source is paused, then stores the lead on the retry', function () {
    $this->source->update(['is_active' => false]);

    postGoogleLead(googleLead($this->google))->assertStatus(503)->assertHeader('Retry-After', '300');

    expect(InboundMessage::query()->sole()->status)->toBe(InboundStatus::Held)
        ->and(Lead::query()->count())->toBe(0);

    $this->source->update(['is_active' => true]);

    postGoogleLead(googleLead($this->google))->assertOk();

    expect(Lead::query()->count())->toBe(1)
        ->and(InboundMessage::query()->sole()->status)->toBe(InboundStatus::Processed);
});

it('asks Google to retry a lead that is still being processed', function () {
    app(InboundRecorder::class)->recordPayload(InboundChannel::GoogleAdsLead, ['lead_id' => 'TeSter-123-lead-0001'], 'TeSter-123-lead-0001', source: $this->source)
        ->forceFill(['status' => InboundStatus::Processing])
        ->save();

    postGoogleLead(googleLead($this->google))->assertStatus(503)->assertHeader('Retry-After', '60');

    expect(Lead::query()->count())->toBe(0);
});

it('replays a failed Google Ads lead but never a test lead', function () {
    $recorder = app(InboundRecorder::class);
    $lead = googleLead($this->google);
    unset($lead['google_key']);

    $failed = $recorder->recordPayload(InboundChannel::GoogleAdsLead, $lead, 'TeSter-123-lead-0001', source: $this->source);
    $failed->forceFill(['status' => InboundStatus::Failed])->save();
    $test = $recorder->recordPayload(InboundChannel::GoogleAdsLead, [...$lead, 'is_test' => true], null, source: $this->source);
    $test->forceFill(['status' => InboundStatus::Failed])->save();

    $replayer = app(InboundReplayer::class);

    expect($replayer->canReplay($test))->toBeFalse();

    $replayer->replay($failed, User::factory()->create());

    expect($failed->refresh()->status)->toBe(InboundStatus::Processed)
        ->and(Lead::query()->sole()->customer_name)->toBe('Ananya Rao');
});

it('keeps Google\'s click ID with the lead\'s attribution, to report its progress back', function () {
    postGoogleLead(googleLead($this->google))->assertOk();

    expect(LeadAttribution::query()->sole()->click_ids)->toBe(['gclid' => 'Cj0KCQiA-test-click']);
});
