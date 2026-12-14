<?php

use App\Enums\DeliveryStatus;
use App\Enums\DistributionStatus;
use App\Enums\LmsMilestone;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Distribution\LeadDistributor;
use App\Services\Outbound\DeliveryProcessor;
use App\Services\Security\RequestSigner;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

const LMS_CREATE_URL = 'https://lms.example.test/api/fynnhub/v1/leads';

beforeEach(function () {
    config([
        'fynnhub.lms.enabled' => true,
        'fynnhub.lms.driver' => 'http',
        'fynnhub.lms.base_url' => 'https://lms.example.test',
        'fynnhub.lms.api_key' => 'lms-test-key',
        'fynnhub.lms.signing_secret' => 'lms-test-secret',
    ]);

    $this->lead = Lead::factory()->create();
    $this->delivery = app(LeadDistributor::class)->queue($this->lead);
});

function deliver(): ?OutboundDelivery
{
    return app(DeliveryProcessor::class)->process(test()->delivery->id);
}

it('sends the lead signed, with its idempotency key, and records the LMS acceptance', function () {
    Http::fake([LMS_CREATE_URL => Http::response(['accepted' => true, 'lms_record_type' => 'ai_customer_record', 'lms_record_id' => '4512', 'warnings' => []], 201)]);

    deliver();

    Http::assertSent(function (Request $request): bool {
        $signingString = RequestSigner::signingString($request->header('X-FynnEdge-Timestamp')[0], 'POST', '/api/fynnhub/v1/leads', $request->body());

        return $request->hasHeader('Authorization', 'Bearer lms-test-key')
            && $request->hasHeader('Idempotency-Key', 'fynnhub:'.test()->lead->central_lead_id.':lead.create')
            && $request->header('X-FynnEdge-Signature')[0] === RequestSigner::signature('lms-test-secret', $signingString)
            && $request['central_lead_id'] === test()->lead->central_lead_id
            && $request['data']['mobile_number'] === test()->lead->contact->mobile;
    });

    expect($this->delivery->fresh())
        ->status->toBe(DeliveryStatus::Delivered)
        ->remote_id->toBe('4512')
        ->and($this->lead->fresh())
        ->distribution_status->toBe(DistributionStatus::Delivered)
        ->lms_record_id->toBe('4512')
        ->lms_milestone->toBe(LmsMilestone::LmsAccepted);
});

it('records a lead the LMS already holds as a duplicate', function () {
    Http::fake([LMS_CREATE_URL => Http::response(['accepted' => false, 'duplicate' => true, 'lms_record_id' => '77'], 409)]);

    deliver();

    expect($this->delivery->fresh()->status)->toBe(DeliveryStatus::Duplicate)
        ->and($this->lead->fresh())
        ->distribution_status->toBe(DistributionStatus::DuplicateInLms)
        ->lms_record_id->toBe('77');
});

it('records a rejection with the LMS reason codes and does not retry it', function () {
    Http::fake([LMS_CREATE_URL => Http::response(['accepted' => false, 'reason_codes' => ['invalid_mobile', 'missing_product']], 422)]);

    deliver();

    expect($this->delivery->fresh())
        ->status->toBe(DeliveryStatus::Rejected)
        ->next_attempt_at->toBeNull()
        ->and($this->lead->fresh())
        ->distribution_status->toBe(DistributionStatus::RejectedByLms)
        ->distribution_reason->toBe('invalid_mobile, missing_product');
});

it('retries on the configured schedule when the LMS is unavailable', function (Closure $reply) {
    Http::fake([LMS_CREATE_URL => $reply]);

    $this->freezeSecond();
    deliver();

    expect($this->delivery->fresh())
        ->status->toBe(DeliveryStatus::Retrying)
        ->attempts->toBe(1)
        ->next_attempt_at->toEqual(now()->addSeconds(60))
        ->and($this->lead->fresh()->distribution_status)->toBe(DistributionStatus::Pending);

    $this->travel(61)->seconds();
    deliver();

    expect($this->delivery->fresh()->next_attempt_at)->toEqual(now()->addSeconds(300));
})->with([
    '503' => [fn () => Http::response(['message' => 'maintenance'], 503)],
    'timeout' => [fn () => Http::failedConnection()],
    '429' => [fn () => Http::response([], 429)],
]);

it('does not take a 2xx without an LMS record id as delivered', function () {
    Http::fake([LMS_CREATE_URL => Http::response('<html>OK</html>', 200)]);

    deliver();

    expect($this->delivery->fresh())
        ->status->toBe(DeliveryStatus::Retrying)
        ->last_error->toContain('without an lms_record_id');
});

it('gives up after the maximum age, marks the lead failed and raises a critical alert', function () {
    Http::fake([LMS_CREATE_URL => Http::response([], 500)]);

    $this->delivery->forceFill(['first_attempted_at' => now()->subHours(72), 'attempts' => 9, 'status' => DeliveryStatus::Retrying])->save();

    deliver();

    expect($this->delivery->fresh()->status)->toBe(DeliveryStatus::Failed)
        ->and($this->lead->fresh()->distribution_status)->toBe(DistributionStatus::Failed)
        ->and(Alert::query()->where('key', 'lms.delivery_failed')->sole()->severity->value)->toBe('critical');
});

it('never sends a delivery that another worker has already claimed', function () {
    Http::fake([LMS_CREATE_URL => Http::response(['accepted' => true, 'lms_record_id' => '1'], 201)]);

    $this->delivery->forceFill(['status' => DeliveryStatus::Sending])->save();

    expect(deliver())->toBeNull();
    Http::assertNothingSent();
});

it('lets an operator retry a failed delivery, and audits it', function () {
    $user = User::factory()->admin()->create();
    $this->delivery->forceFill(['status' => DeliveryStatus::Failed, 'first_attempted_at' => now()->subDays(4)])->save();

    app(DeliveryProcessor::class)->retryNow($this->delivery, $user);

    expect($this->delivery->fresh())
        ->status->toBe(DeliveryStatus::Retrying)
        ->first_attempted_at->toBeGreaterThan(now()->subMinute())
        ->and(AuditLog::query()->where('action', 'delivery.retried')->where('user_id', $user->id)->exists())->toBeTrue();
});
