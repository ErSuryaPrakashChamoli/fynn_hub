<?php

use App\Enums\DeliveryStatus;
use App\Enums\DeliveryTarget;
use App\Enums\StatusHistoryKind;
use App\Models\Lead;
use App\Models\OutboundDelivery;
use App\Services\Leads\LeadTimeline;
use App\Services\Outbound\DeliveryProcessor;
use App\Services\Security\RequestSigner;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

uses(LazilyRefreshDatabase::class);

const WEBSITE_STATUS_URL = 'https://www.fynnedge.test/api/fynnhub/lead-status';

beforeEach(function () {
    config([
        'fynnhub.website.status_push.enabled' => true,
        'fynnhub.website.status_push.url' => WEBSITE_STATUS_URL,
        'fynnhub.website.status_push.api_key' => 'website-key',
        'fynnhub.website.status_push.signing_secret' => 'website-secret',
    ]);
});

function recordChange(Lead $lead): void
{
    app(LeadTimeline::class)->record($lead, StatusHistoryKind::Lms, 'Assigned to Priya', 'lms_accepted', 'assigned');
}

it('queues a status push for a website lead when its status changes', function () {
    $lead = Lead::factory()->create(['website_lead_id' => 'fynnedge:enquiry:42']);

    recordChange($lead);

    $delivery = OutboundDelivery::query()->where('target', DeliveryTarget::Website)->sole();

    expect($delivery->event)->toBe('lead.status_changed')
        ->and($delivery->payload['website_lead_id'])->toBe('fynnedge:enquiry:42')
        ->and($delivery->payload['change'])->toBe(['kind' => 'lms', 'status' => 'assigned', 'label' => 'Assigned to Priya'])
        ->and($delivery->payload['lead']['central_lead_id'])->toBe($lead->central_lead_id)
        ->and($delivery->payload['lead'])->not->toHaveKey('history');
});

it('sends the push signed and marks it delivered', function () {
    Http::fake([WEBSITE_STATUS_URL => Http::response(['received' => true])]);
    $lead = Lead::factory()->create(['website_lead_id' => 'fynnedge:enquiry:42']);
    recordChange($lead);
    $delivery = OutboundDelivery::query()->where('target', DeliveryTarget::Website)->sole();

    app(DeliveryProcessor::class)->process($delivery->id);

    expect($delivery->refresh()->status)->toBe(DeliveryStatus::Delivered);

    Http::assertSent(function (Request $request) use ($delivery): bool {
        $expected = RequestSigner::signature('website-secret', RequestSigner::signingString($request->header(RequestSigner::TimestampHeader)[0], 'POST', '/api/fynnhub/lead-status', $request->body()));

        return $request->hasHeader('Authorization', 'Bearer website-key')
            && $request->header('Idempotency-Key')[0] === $delivery->idempotency_key
            && hash_equals($expected, $request->header(RequestSigner::SignatureHeader)[0]);
    });
});

it('does not push leads that did not come from the website', function () {
    recordChange(Lead::factory()->create(['website_lead_id' => null]));

    expect(OutboundDelivery::query()->where('target', DeliveryTarget::Website)->exists())->toBeFalse();
});

it('does not push anything while the status push is off', function () {
    config(['fynnhub.website.status_push.enabled' => false]);

    recordChange(Lead::factory()->create(['website_lead_id' => 'fynnedge:enquiry:42']));

    expect(OutboundDelivery::query()->where('target', DeliveryTarget::Website)->exists())->toBeFalse();
});
