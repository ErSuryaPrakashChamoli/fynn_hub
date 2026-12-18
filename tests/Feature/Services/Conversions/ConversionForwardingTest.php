<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\ConsentChannel;
use App\Enums\ConsentPurpose;
use App\Enums\ConsentStatus;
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
use App\Models\HttpCallLog;
use App\Models\Lead;
use App\Models\LeadAttribution;
use App\Models\LeadLmsState;
use App\Models\LeadStatusChange;
use App\Models\LeadSubmission;
use App\Models\OutboundDelivery;
use App\Models\Workspace;
use App\Services\Leads\LeadTimeline;
use App\Services\Outbound\DeliveryProcessor;
use App\Services\Outbound\OutboundDispatcher;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Asia/Kolkata'));
    config(['fynnhub.meta.graph_version' => 'v27.0']);
});

/**
 * A website lead whose person answered the question about sharing with ad
 * platforms, with the click identifiers that came with it.
 *
 * @param  array<string, string>  $clickIds
 * @param  array<string, mixed>  $attributes
 */
function measuredLead(array $clickIds = ['ga_client_id' => '1234567890.1765960000'], ?ConsentStatus $answer = ConsentStatus::Granted, array $attributes = [], string $mobile = '9876543210'): Lead
{
    $email = $mobile === '9876543210' ? 'Asha.Mehta@Gmail.com' : 'lead'.$mobile.'@example.com';
    $contact = Contact::factory()->withMobile($mobile)->withEmail($email)->create(['name' => 'Asha Mehta']);
    $lead = Lead::factory()->create(['contact_id' => $contact->id, 'channel' => LeadChannel::Website, 'received_at' => now()->subHour(), ...$attributes]);
    $submission = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id]);
    LeadAttribution::query()->create(['lead_submission_id' => $submission->id, 'lead_id' => $lead->id, 'utm_source' => 'google', 'click_ids' => $clickIds]);

    if ($answer !== null) {
        ConsentRecord::factory()->create(['contact_id' => $contact->id, 'lead_id' => $lead->id, 'purpose' => ConsentPurpose::AdMeasurement, 'channel' => ConsentChannel::Any, 'status' => $answer, 'captured_at' => now()->subHour()]);
    }

    return $lead;
}

/**
 * Record that the lead reached the stage, as intake and the LMS do.
 */
function reachStage(Lead $lead, ConversionStage $stage, ?CarbonInterface $at = null): void
{
    $stage === ConversionStage::Received
        ? app(LeadTimeline::class)->record($lead, StatusHistoryKind::Intake, 'Lead received', null, 'received', occurredAt: $at)
        : app(LeadTimeline::class)->record($lead, StatusHistoryKind::Lms, $stage->getLabel(), null, $stage->value, occurredAt: $at);
}

/**
 * Answer every Conversions API request with a fixture.
 *
 * @param  array<string, string>  $replace
 */
function answerMeta(string $fixture, int $status = 200, array $replace = ['RECEIVED' => '1']): void
{
    Http::fake(['graph.facebook.com/*' => Http::response(jsonFixture('conversions/'.$fixture, $replace), $status)]);
}

/**
 * The conversions queued for a lead, by the event they report.
 *
 * @return array<string, DeliveryStatus>
 */
function conversionDeliveries(): array
{
    return OutboundDelivery::query()->orderBy('id')->get()
        ->mapWithKeys(fn (OutboundDelivery $delivery): array => [$delivery->target->value.':'.$delivery->event => $delivery->status])
        ->all();
}

it('reports a consenting lead\'s arrival to GA4 as the visitor\'s event, with hashed contact details', function () {
    ConversionDestination::factory()->create(['account_id' => 'G-ABC123DEF4', 'secret' => 'ga4-secret-value']);
    Http::fake(['www.google-analytics.com/*' => Http::response(null, 204)]);

    reachStage(measuredLead(), ConversionStage::Received);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://www.google-analytics.com/mp/collect?measurement_id=G-ABC123DEF4&api_secret=ga4-secret-value'
        && $request->data() === [
            'client_id' => '1234567890.1765960000',
            'timestamp_micros' => now()->getTimestamp() * 1_000_000,
            'consent' => ['ad_user_data' => 'GRANTED', 'ad_personalization' => 'DENIED'],
            'user_data' => [
                'sha256_email_address' => [hash('sha256', 'ashamehta@gmail.com')],
                'sha256_phone_number' => [hash('sha256', '+919876543210')],
            ],
            'events' => [['name' => 'generate_lead', 'params' => ['lead_source' => 'website']]],
        ]);
    expect(OutboundDelivery::query()->sole())
        ->target->toBe(DeliveryTarget::Ga4)
        ->event->toBe('conversion.received')
        ->status->toBe(DeliveryStatus::Delivered)
        ->attempts->toBe(1);
});

it('reports nothing about a person who has not said yes to sharing with ad platforms', function (?ConsentStatus $answer) {
    ConversionDestination::factory()->create();
    ConversionDestination::factory()->meta()->create();
    Http::fake();

    reachStage(measuredLead(['ga_client_id' => '1234567890.1765960000'], $answer), ConversionStage::Received);

    expect(OutboundDelivery::query()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'never asked' => [null],
    'said no' => [ConsentStatus::Denied],
    'withdrew' => [ConsentStatus::Withdrawn],
]);

it('follows the latest answer: a yes after a no is reported, a no after a yes is not', function () {
    ConversionDestination::factory()->meta()->create();
    answerMeta('meta_events_received');
    $changedMind = measuredLead([], ConsentStatus::Denied);
    ConsentRecord::factory()->create(['contact_id' => $changedMind->contact_id, 'purpose' => ConsentPurpose::AdMeasurement, 'channel' => ConsentChannel::Any, 'status' => ConsentStatus::Granted, 'captured_at' => now()]);
    $withdrew = measuredLead(mobile: '9876500001');
    ConsentRecord::factory()->create(['contact_id' => $withdrew->contact_id, 'purpose' => ConsentPurpose::AdMeasurement, 'channel' => ConsentChannel::Any, 'status' => ConsentStatus::Withdrawn, 'captured_at' => now()]);

    reachStage($changedMind, ConversionStage::Received);
    reachStage($withdrew, ConversionStage::Received);

    expect(OutboundDelivery::query()->pluck('lead_id')->all())->toBe([$changedMind->id]);
});

it('sends nothing, and cancels the conversion, when the person withdraws before it goes', function () {
    ConversionDestination::factory()->meta()->create();
    Http::fake();
    Queue::fake();
    $lead = measuredLead();
    reachStage($lead, ConversionStage::Received);
    ConsentRecord::factory()->create(['contact_id' => $lead->contact_id, 'purpose' => ConsentPurpose::AdMeasurement, 'channel' => ConsentChannel::Any, 'status' => ConsentStatus::Withdrawn, 'captured_at' => now()]);

    app(DeliveryProcessor::class)->process(OutboundDelivery::query()->sole()->id);

    Http::assertNothingSent();
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Cancelled)
        ->last_error->toBe('Not sent: the person no longer agrees to sharing with ad platforms.');
});

it('sends nothing about a person whose details were erased after the conversion was queued', function () {
    ConversionDestination::factory()->meta()->create();
    Http::fake();
    Queue::fake();
    $lead = measuredLead();
    reachStage($lead, ConversionStage::Received);
    $lead->contact->forceFill(['erased_at' => now()])->save();

    app(DeliveryProcessor::class)->process(OutboundDelivery::query()->sole()->id);

    Http::assertNothingSent();
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Cancelled)
        ->last_error->toBe('Not sent: the person\'s details were erased.');
});

it('reports each stage to a destination once, however often the change is recorded', function () {
    ConversionDestination::factory()->create();
    Http::fake(['www.google-analytics.com/*' => Http::response(null, 204)]);
    $lead = measuredLead();

    reachStage($lead, ConversionStage::Received);
    reachStage($lead, ConversionStage::Received);
    reachStage($lead, ConversionStage::Qualified);
    reachStage($lead, ConversionStage::Qualified);

    Http::assertSentCount(2);
    expect(conversionDeliveries())->toBe([
        'ga4:conversion.received' => DeliveryStatus::Delivered,
        'ga4:conversion.qualified' => DeliveryStatus::Delivered,
    ]);
});

it('reports the earlier sales stages a lead skipped, each once, but only those the destination receives', function () {
    ConversionDestination::factory()->create();
    Http::fake(['www.google-analytics.com/*' => Http::response(null, 204)]);
    $lead = measuredLead();

    reachStage($lead, ConversionStage::Approved);
    reachStage($lead, ConversionStage::Disbursed);

    expect(conversionDeliveries())->toBe([
        'ga4:conversion.qualified' => DeliveryStatus::Delivered,
        'ga4:conversion.application' => DeliveryStatus::Delivered,
        'ga4:conversion.disbursed' => DeliveryStatus::Delivered,
    ]);
    Http::assertSent(fn (Request $request): bool => $request['events'][0]['name'] === 'close_convert_lead');
});

it('reports to GA4 only leads that came with the visitor\'s Google Analytics client ID', function () {
    ConversionDestination::factory()->create();
    ConversionDestination::factory()->meta()->create();
    answerMeta('meta_events_received');

    reachStage(measuredLead(['fbclid' => 'IwAR2xYz0123456789abc']), ConversionStage::Received);

    expect(conversionDeliveries())->toBe(['meta_capi:conversion.received' => DeliveryStatus::Delivered]);
});

it('reports only to the lead\'s own client, and only to destinations that are on', function () {
    $otherClient = Workspace::factory()->create();
    ConversionDestination::factory()->create(['workspace_id' => $otherClient->id]);
    ConversionDestination::factory()->meta()->inactive()->create();
    Http::fake();

    reachStage(measuredLead(), ConversionStage::Received);

    expect(OutboundDelivery::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('refuses, without sending, an event older than the platform takes', function (string $platform, int $hoursAgo, DeliveryStatus $status) {
    ConversionDestination::factory()->{$platform}()->create();
    Http::fake([
        'www.google-analytics.com/*' => Http::response(null, 204),
        'graph.facebook.com/*' => Http::response(jsonFixture('conversions/meta_events_received', ['RECEIVED' => '1'])),
    ]);

    reachStage(measuredLead(), ConversionStage::Received, now()->subHours($hoursAgo));

    expect(OutboundDelivery::query()->sole()->status)->toBe($status);
    Http::assertSentCount($status === DeliveryStatus::Delivered ? 1 : 0);
})->with([
    'GA4, 71 hours ago' => ['ga4', 71, DeliveryStatus::Delivered],
    'GA4, 73 hours ago' => ['ga4', 73, DeliveryStatus::Rejected],
    'Meta, 6 days ago' => ['meta', 6 * 24, DeliveryStatus::Delivered],
    'Meta, 8 days ago' => ['meta', 8 * 24, DeliveryStatus::Rejected],
]);

it('sends a Meta lead form lead as a CRM lead stage with its Meta lead ID', function () {
    ConversionDestination::factory()->meta()->create(['account_id' => '987654321012345', 'secret' => 'EAAG-dataset-token', 'test_event_code' => 'TEST12345']);
    answerMeta('meta_events_received');
    $lead = measuredLead([], ConsentStatus::Granted, ['channel' => LeadChannel::Facebook, 'meta_lead_id' => '1234567890123456']);

    reachStage($lead, ConversionStage::Qualified);

    $delivery = OutboundDelivery::query()->sole();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://graph.facebook.com/v27.0/987654321012345/events?access_token=EAAG-dataset-token'
        && $request->data() === ['data' => [[
            'event_name' => 'QualifiedLead',
            'event_time' => now()->getTimestamp(),
            'event_id' => $delivery->uuid,
            'action_source' => 'system_generated',
            'user_data' => [
                'em' => [hash('sha256', 'asha.mehta@gmail.com')],
                'ph' => [hash('sha256', '919876543210')],
                'external_id' => [hash('sha256', $lead->central_lead_id)],
                'country' => [hash('sha256', 'in')],
                'lead_id' => 1234567890123456,
            ],
            'custom_data' => ['event_source' => 'crm', 'lead_event_source' => 'FynnEdge Lead Intelligence'],
        ]]]);
    expect($delivery)
        ->status->toBe(DeliveryStatus::Delivered)
        ->remote_id->toBe('A4bq9Hc2Xn7RkLm3Zp0Ts1v');
});

it('sends other leads to Meta as standard events, building the click cookie from the fbclid', function () {
    ConversionDestination::factory()->meta()->create();
    answerMeta('meta_events_received');
    $lead = measuredLead(['fbclid' => 'IwAR2xYz0123456789abc', 'fbp' => 'fb.1.1765960000000.1234567890']);

    reachStage($lead, ConversionStage::Received);

    Http::assertSent(fn (Request $request): bool => $request['data'][0]['event_name'] === 'Lead'
        && $request['data'][0]['user_data']['fbc'] === 'fb.1.'.$lead->received_at->getTimestampMs().'.IwAR2xYz0123456789abc'
        && $request['data'][0]['user_data']['fbp'] === 'fb.1.1765960000000.1234567890'
        && ! isset($request['data'][0]['user_data']['lead_id'])
        && ! isset($request['data'][0]['custom_data']));
});

it('sends the approved amount only when the destination is set to send amounts', function (bool $withValues, int $approvedAmount, ?array $approvedData) {
    ConversionDestination::factory()->meta()->create(['send_values' => $withValues]);
    answerMeta('meta_events_received');
    $lead = measuredLead();
    LeadLmsState::query()->create(['lead_id' => $lead->id, 'approved_amount' => $approvedAmount]);

    reachStage($lead, ConversionStage::Approved);

    $sent = Http::recorded()->mapWithKeys(fn (array $call): array => [$call[0]['data'][0]['event_name'] => $call[0]['data'][0]['custom_data'] ?? null])->all();
    expect($sent)->toBe(['QualifiedLead' => null, 'SubmitApplication' => null, 'ApprovedLead' => $approvedData]);
})->with([
    'amounts on' => [true, 2500000, ['value' => 2500000.0, 'currency' => 'INR']],
    'amounts on, but none recorded' => [true, 0, null],
    'amounts off' => [false, 2500000, null],
]);

it('reports amounts in the organization\'s currency', function () {
    $this->organization->update(['settings' => ['currency' => 'AED']]);
    ConversionDestination::factory()->meta()->create(['send_values' => true]);
    answerMeta('meta_events_received');
    $lead = measuredLead();
    LeadLmsState::query()->create(['lead_id' => $lead->id, 'approved_amount' => 2500000]);

    reachStage($lead, ConversionStage::Approved);

    Http::assertSent(fn (Request $request): bool => ($request['data'][0]['custom_data'] ?? null) === ['value' => 2500000.0, 'currency' => 'AED']);
});

it('reads each Meta answer: received, refused, worth retrying, or a dead token', function (int $status, array $replace, DeliveryStatus $outcome, ?string $error) {
    ConversionDestination::factory()->meta()->create();
    answerMeta($status === 200 ? 'meta_events_received' : 'meta_error', $status, $replace);

    reachStage(measuredLead(), ConversionStage::Received);

    expect(OutboundDelivery::query()->sole())
        ->status->toBe($outcome)
        ->last_error->toBe($error);
})->with([
    'received' => [200, ['RECEIVED' => '1'], DeliveryStatus::Delivered, null],
    'answered without recording it' => [200, ['RECEIVED' => '0'], DeliveryStatus::Failed, 'Meta answered without recording the event.'],
    'an invalid parameter' => [400, ['CODE' => '100', 'TRANSIENT' => 'false', 'MESSAGE' => 'Invalid parameter', 'TITLE' => 'Invalid parameter', 'USER_MESSAGE' => 'The event time is not valid.'], DeliveryStatus::Rejected, 'Meta refused the event (100): The event time is not valid.'],
    'a temporary error' => [500, ['CODE' => '2', 'TRANSIENT' => 'true', 'MESSAGE' => 'Service temporarily unavailable', 'TITLE' => 'Try again', 'USER_MESSAGE' => 'Please retry.'], DeliveryStatus::Retrying, 'Meta refused the event (2): Please retry.'],
    'marked as transient' => [400, ['CODE' => '1200', 'TRANSIENT' => 'true', 'MESSAGE' => 'Temporary issue', 'TITLE' => 'Retry', 'USER_MESSAGE' => 'Try again later.'], DeliveryStatus::Retrying, 'Meta refused the event (1200): Try again later.'],
    'too many calls' => [400, ['CODE' => '4', 'TRANSIENT' => 'false', 'MESSAGE' => 'Application request limit reached', 'TITLE' => 'Limit', 'USER_MESSAGE' => 'Too many calls.'], DeliveryStatus::Retrying, 'Meta refused the event (4): Too many calls.'],
    'busy (429)' => [429, ['CODE' => '80004', 'TRANSIENT' => 'false', 'MESSAGE' => 'There have been too many calls', 'TITLE' => 'Busy', 'USER_MESSAGE' => 'Too many calls to this dataset.'], DeliveryStatus::Retrying, 'Meta refused the event (80004): Too many calls to this dataset.'],
    'a server error' => [503, ['CODE' => '99', 'TRANSIENT' => 'false', 'MESSAGE' => 'Unknown error', 'TITLE' => 'Error', 'USER_MESSAGE' => 'Something went wrong.'], DeliveryStatus::Retrying, 'Meta refused the event (99): Something went wrong.'],
    'an expired session (401)' => [401, ['CODE' => '102', 'TRANSIENT' => 'false', 'MESSAGE' => 'Session key invalid', 'TITLE' => 'Session', 'USER_MESSAGE' => 'The session is no longer valid.'], DeliveryStatus::Failed, 'Meta no longer accepts the access token (102). Paste a new one under Marketing → Conversion destinations.'],
    'a dead token' => [400, ['CODE' => '190', 'TRANSIENT' => 'false', 'MESSAGE' => 'Error validating access token', 'TITLE' => 'Token', 'USER_MESSAGE' => 'The session has expired.'], DeliveryStatus::Failed, 'Meta no longer accepts the access token (190). Paste a new one under Marketing → Conversion destinations.'],
]);

it('raises a critical alert when Meta no longer accepts the dataset\'s token', function () {
    $destination = ConversionDestination::factory()->meta()->create();
    answerMeta('meta_error', 400, ['CODE' => '190', 'TRANSIENT' => 'false', 'MESSAGE' => 'Error validating access token', 'TITLE' => 'Token', 'USER_MESSAGE' => 'The session has expired.']);

    reachStage(measuredLead(), ConversionStage::Received);

    expect(Alert::query()->where('key', 'conversions.token_invalid.'.$destination->id)->sole())
        ->severity->toBe(AlertSeverity::Critical)
        ->status->toBe(AlertStatus::Open);
});

it('reads each GA4 answer: only a busy or unreachable server is tried again', function (Closure $answer, DeliveryStatus $outcome) {
    ConversionDestination::factory()->create();
    Http::fake(['www.google-analytics.com/*' => $answer]);

    reachStage(measuredLead(), ConversionStage::Received);

    expect(OutboundDelivery::query()->sole()->status)->toBe($outcome);
})->with([
    'received (204)' => [fn () => fn () => Http::response(null, 204), DeliveryStatus::Delivered],
    'busy (429)' => [fn () => fn () => Http::response(null, 429), DeliveryStatus::Retrying],
    'server error (503)' => [fn () => fn () => Http::response(null, 503), DeliveryStatus::Retrying],
    'unreachable' => [fn () => fn () => throw new ConnectionException('Connection timed out'), DeliveryStatus::Retrying],
    'refused (400)' => [fn () => fn () => Http::response(null, 400), DeliveryStatus::Failed],
]);

it('sends the same event ID on a retry, so Meta can drop a repeat', function () {
    ConversionDestination::factory()->meta()->create();
    $answers = [
        Http::response(jsonFixture('conversions/meta_error', ['CODE' => '2', 'TRANSIENT' => 'true', 'MESSAGE' => 'Unavailable', 'TITLE' => 'Retry', 'USER_MESSAGE' => 'Please retry.']), 503),
        Http::response(jsonFixture('conversions/meta_events_received', ['RECEIVED' => '1'])),
    ];
    Http::fake(['graph.facebook.com/*' => function () use (&$answers) {
        return array_shift($answers);
    }]);

    reachStage(measuredLead(), ConversionStage::Received);
    $this->travel(2)->minutes();
    $delivery = OutboundDelivery::query()->sole();
    app(DeliveryProcessor::class)->process($delivery->id);

    $eventIds = Http::recorded()->map(fn (array $call): string => $call[0]['data'][0]['event_id'])->all();
    expect($eventIds)->toBe([$delivery->uuid, $delivery->uuid])
        ->and($delivery->fresh())->status->toBe(DeliveryStatus::Delivered)->attempts->toBe(2);
});

it('raises a warning when conversions cannot be reported, and clears it when one gets through', function () {
    $destination = ConversionDestination::factory()->create();
    $status = 400;
    Http::fake(['www.google-analytics.com/*' => function () use (&$status) {
        return Http::response(null, $status);
    }]);

    reachStage(measuredLead(), ConversionStage::Received);
    $alert = Alert::query()->where('key', 'conversions.failed.'.$destination->id)->sole();
    $status = 204;
    reachStage(measuredLead(mobile: '9876500001'), ConversionStage::Received);

    expect($alert->severity)->toBe(AlertSeverity::Warning)
        ->and($alert->integration)->toBe(Integration::Google)
        ->and($alert->fresh()->status)->toBe(AlertStatus::Resolved);
});

it('counts a conversion platform as connected only while a client reports to it', function () {
    $dispatcher = app(OutboundDispatcher::class);

    expect($dispatcher->isEnabled(DeliveryTarget::Ga4))->toBeFalse();

    $destination = ConversionDestination::factory()->create();

    expect($dispatcher->isEnabled(DeliveryTarget::Ga4))->toBeTrue()
        ->and($dispatcher->isEnabled(DeliveryTarget::MetaConversions))->toBeFalse();

    $destination->update(['is_active' => false]);

    expect($dispatcher->isEnabled(DeliveryTarget::Ga4))->toBeFalse();
});

it('reports one stage to each of the client\'s destinations', function () {
    ConversionDestination::factory()->create();
    ConversionDestination::factory()->meta()->create();
    Http::fake([
        'www.google-analytics.com/*' => Http::response(null, 204),
        'graph.facebook.com/*' => Http::response(jsonFixture('conversions/meta_events_received', ['RECEIVED' => '1'])),
    ]);

    reachStage(measuredLead(), ConversionStage::Received);

    expect(conversionDeliveries())->toBe([
        'ga4:conversion.received' => DeliveryStatus::Delivered,
        'meta_capi:conversion.received' => DeliveryStatus::Delivered,
    ]);
});

it('queues nothing about a person whose details were erased', function () {
    ConversionDestination::factory()->meta()->create();
    Http::fake();
    $lead = measuredLead();
    $lead->contact->forceFill(['erased_at' => now()])->save();

    reachStage($lead->fresh(), ConversionStage::Received);

    expect(OutboundDelivery::query()->count())->toBe(0);
});

it('counts only a lead\'s arrival and its sales milestones as stages', function (StatusHistoryKind $kind, string $to, ?ConversionStage $stage) {
    expect(ConversionStage::fromChange(new LeadStatusChange(['kind' => $kind, 'to_value' => $to])))->toBe($stage);
})->with([
    'arrival' => [StatusHistoryKind::Intake, 'received', ConversionStage::Received],
    'details corrected' => [StatusHistoryKind::Intake, 'corrected', null],
    'delivered to the LMS' => [StatusHistoryKind::Distribution, 'delivered', null],
    'contacted' => [StatusHistoryKind::Lms, 'contacted', null],
    'qualified' => [StatusHistoryKind::Lms, 'qualified', ConversionStage::Qualified],
    'disbursed' => [StatusHistoryKind::Lms, 'disbursed', ConversionStage::Disbursed],
    'not interested' => [StatusHistoryKind::Lms, 'not_interested', null],
]);

it('cancels, without sending, a conversion its destination no longer takes', function (Closure $change, string $error) {
    $destination = ConversionDestination::factory()->meta()->create();
    Http::fake();
    Queue::fake();
    reachStage(measuredLead(), ConversionStage::Received);
    $change($destination);

    app(DeliveryProcessor::class)->process(OutboundDelivery::query()->sole()->id);

    Http::assertNothingSent();
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Cancelled)
        ->last_error->toBe(str_replace('ACCOUNT', $destination->account_id, $error));
})->with([
    'switched off' => [fn (ConversionDestination $destination) => $destination->update(['is_active' => false]), 'Not sent: reporting to Meta Conversions API ACCOUNT was switched off.'],
    'stage no longer reported' => [fn (ConversionDestination $destination) => $destination->update(['stages' => ['qualified' => 'QualifiedLead']]), 'Not sent: Meta Conversions API ACCOUNT no longer receives the Lead received stage.'],
]);

it('keeps the GA4 API secret out of the call log', function () {
    ConversionDestination::factory()->create(['account_id' => 'G-ABC123DEF4', 'secret' => 'ga4-secret-value']);
    Http::fake(['www.google-analytics.com/*' => Http::response(null, 204)]);

    reachStage(measuredLead(), ConversionStage::Received);

    expect(HttpCallLog::query()->sole()->url)->toBe('https://www.google-analytics.com/mp/collect?measurement_id=G-ABC123DEF4&api_secret=REDACTED');
});

it('gives up on a conversion still refused when the retry window has passed', function () {
    ConversionDestination::factory()->create();
    Http::fake(['www.google-analytics.com/*' => Http::response(null, 503)]);
    Queue::fake();
    reachStage(measuredLead(), ConversionStage::Received);
    $delivery = OutboundDelivery::query()->sole();
    $delivery->forceFill(['status' => DeliveryStatus::Retrying, 'attempts' => 4, 'first_attempted_at' => now()->subHours(71)])->save();

    app(DeliveryProcessor::class)->process($delivery->id);

    expect($delivery->fresh())->status->toBe(DeliveryStatus::Failed)->completed_at->not->toBeNull();
});

it('uses the identifiers of the lead\'s latest submission first', function () {
    ConversionDestination::factory()->create();
    Http::fake(['www.google-analytics.com/*' => Http::response(null, 204)]);
    $lead = measuredLead(['ga_client_id' => '1111111111.1765000000', 'gclid' => 'Cj0KCQiA_first_visit']);
    $later = LeadSubmission::factory()->create(['lead_id' => $lead->id, 'lead_source_id' => $lead->lead_source_id]);
    LeadAttribution::query()->create(['lead_submission_id' => $later->id, 'lead_id' => $lead->id, 'click_ids' => ['ga_client_id' => '2222222222.1765900000']]);

    reachStage($lead, ConversionStage::Received);

    expect($lead->clickIds())->toBe(['ga_client_id' => '2222222222.1765900000', 'gclid' => 'Cj0KCQiA_first_visit']);
    Http::assertSent(fn (Request $request): bool => $request['client_id'] === '2222222222.1765900000');
});

it('refuses, without sending, a GA4 conversion whose client ID is gone when it is sent', function () {
    ConversionDestination::factory()->create();
    Http::fake();
    Queue::fake();
    $lead = measuredLead();
    reachStage($lead, ConversionStage::Received);
    LeadAttribution::query()->where('lead_id', $lead->id)->update(['click_ids' => null]);

    app(DeliveryProcessor::class)->process(OutboundDelivery::query()->sole()->id);

    Http::assertNothingSent();
    expect(OutboundDelivery::query()->sole())
        ->status->toBe(DeliveryStatus::Rejected)
        ->last_error->toBe('Not sent: no Google Analytics client ID came with this lead.');
});

it('never dates an event after the moment it is sent', function () {
    ConversionDestination::factory()->create();
    ConversionDestination::factory()->meta()->create();
    Http::fake([
        'www.google-analytics.com/*' => Http::response(null, 204),
        'graph.facebook.com/*' => Http::response(jsonFixture('conversions/meta_events_received', ['RECEIVED' => '1'])),
    ]);

    reachStage(measuredLead(), ConversionStage::Received, now()->addMinutes(10));

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://www.google-analytics.com/')
        && $request['timestamp_micros'] === now()->getTimestamp() * 1_000_000);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/')
        && $request['data'][0]['event_time'] === now()->getTimestamp());
});

it('sends the click cookie the website read rather than building one', function () {
    ConversionDestination::factory()->meta()->create();
    answerMeta('meta_events_received');

    reachStage(measuredLead(['fbclid' => 'IwAR2xYz0123456789abc', 'fbc' => 'fb.1.1765000000000.IwAR_cookie_value_1']), ConversionStage::Received);

    Http::assertSent(fn (Request $request): bool => $request['data'][0]['user_data']['fbc'] === 'fb.1.1765000000000.IwAR_cookie_value_1');
});

it('treats a lead as from a Meta lead form only when its Meta lead ID has Meta\'s length', function () {
    ConversionDestination::factory()->meta()->create();
    answerMeta('meta_events_received');

    reachStage(measuredLead([], ConsentStatus::Granted, ['channel' => LeadChannel::Facebook, 'meta_lead_id' => '123456789']), ConversionStage::Received);

    Http::assertSent(fn (Request $request): bool => ! isset($request['data'][0]['user_data']['lead_id'])
        && ! isset($request['data'][0]['custom_data']));
});

it('queues nothing for a stage whose event name was left blank', function () {
    ConversionDestination::factory()->meta()->create(['stages' => ['received' => '', 'qualified' => 'QualifiedLead']]);
    Http::fake();
    Queue::fake();

    reachStage(measuredLead(), ConversionStage::Received);

    expect(OutboundDelivery::query()->count())->toBe(0);
});
