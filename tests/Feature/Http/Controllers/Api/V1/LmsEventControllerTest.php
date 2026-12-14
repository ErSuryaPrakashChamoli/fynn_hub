<?php

use App\Enums\ApiClientKind;
use App\Enums\DistributionStatus;
use App\Enums\InboundStatus;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Models\Alert;
use App\Models\InboundMessage;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\LmsEmployee;
use Database\Seeders\LmsStatusMappingSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->seed(LmsStatusMappingSeeder::class);
    $this->lms = issueApiClient(ApiClientKind::Lms);
    $this->lead = Lead::factory()->create();
});

/**
 * @param  array<string, mixed>  $data
 * @return array<string, mixed>
 */
function lmsEvent(Lead $lead, int $sequence, string $type, array $data = []): array
{
    return [
        'event_id' => 'evt_'.Str::ulid(),
        'event_type' => $type,
        'event_version' => 1,
        'occurred_at' => now()->toIso8601String(),
        'central_lead_id' => $lead->central_lead_id,
        'lms_record_type' => 'ai_customer_record',
        'lms_record_id' => '4512',
        'sequence' => $sequence,
        'data' => $data,
    ];
}

function postLmsEvents(array $body): TestResponse
{
    return signedRequest(test()->lms, 'POST', '/api/v1/lms/events', $body);
}

it('applies an assignment event from the contract fixture', function () {
    $event = jsonFixture('lms/lead_assigned', ['CENTRAL_LEAD_ID' => $this->lead->central_lead_id]);

    postLmsEvents($event)->assertAccepted()->assertJson(['accepted' => [$event['event_id']]]);

    $lead = $this->lead->fresh();

    expect($lead)
        ->lms_milestone->toBe(LmsMilestone::Assigned)
        ->lms_record_id->toBe('4512')
        ->distribution_status->toBe(DistributionStatus::Delivered)
        ->and($lead->lmsState)
        ->assignee_name->toBe('Priya Sharma')
        ->manager_name->toBe('Anil Kapoor')
        ->team_leader_name->toBe('Neha Gupta')
        ->lms_lead_id->toBe('LD-88123')
        ->last_sequence->toBe(1)
        ->and(LmsEmployee::query()->count())->toBe(3);
});

it('stores the time an LMS event happened converted from India time to UTC', function () {
    postLmsEvents(jsonFixture('lms/lead_assigned', ['CENTRAL_LEAD_ID' => $this->lead->central_lead_id]))->assertAccepted();

    expect($this->lead->fresh()->lmsState->last_event_at->toIso8601String())->toBe('2026-12-04T05:30:00+00:00');
});

it('records each event once, whatever the number of deliveries', function () {
    $event = lmsEvent($this->lead, 1, 'lead.assigned', ['assignee' => ['name' => 'Priya Sharma']]);

    postLmsEvents($event)->assertAccepted();
    postLmsEvents($event)->assertAccepted()->assertJson(['accepted' => [], 'duplicates' => [$event['event_id']]]);

    expect(InboundMessage::query()->count())->toBe(1);
});

it('holds an event that arrives ahead of its sequence until the missing one comes', function () {
    $second = lmsEvent($this->lead, 2, 'lead.follow_up_recorded', ['follow_up_status' => 'Interested']);
    $first = lmsEvent($this->lead, 1, 'lead.assigned', ['assignee' => ['name' => 'Priya Sharma']]);

    postLmsEvents($second)->assertAccepted();

    expect(InboundMessage::query()->sole()->status)->toBe(InboundStatus::Held)
        ->and($this->lead->fresh()->lms_milestone)->toBeNull();

    postLmsEvents($first)->assertAccepted();

    expect($this->lead->fresh()->lms_milestone)->toBe(LmsMilestone::Contacted)
        ->and($this->lead->fresh()->lmsState->last_sequence)->toBe(2)
        ->and(InboundMessage::query()->where('status', InboundStatus::Processed)->count())->toBe(2);
});

it('accepts several events in one request', function () {
    postLmsEvents(['events' => [
        lmsEvent($this->lead, 1, 'lead.assigned', ['assignee' => ['name' => 'Priya Sharma']]),
        lmsEvent($this->lead, 2, 'lead.follow_up_recorded', ['follow_up_status' => 'Eligible']),
    ]])->assertAccepted()->assertJsonCount(2, 'accepted');

    expect($this->lead->fresh()->lms_milestone)->toBe(LmsMilestone::Qualified);
});

it('ignores an event whose sequence is not newer than the last one applied', function () {
    postLmsEvents(lmsEvent($this->lead, 1, 'lead.follow_up_recorded', ['follow_up_status' => 'Eligible']))->assertAccepted();
    postLmsEvents(lmsEvent($this->lead, 1, 'lead.follow_up_recorded', ['follow_up_status' => 'Not Interested']))->assertAccepted();

    expect($this->lead->fresh()->lms_outcome)->toBeNull()
        ->and(InboundMessage::query()->latest('id')->first()->status_reason)->toContain('not newer');
});

it('sets an outcome and clears it when the LMS revives the lead', function () {
    postLmsEvents(lmsEvent($this->lead, 1, 'lead.follow_up_recorded', ['follow_up_status' => 'Not Interested']))->assertAccepted();

    expect($this->lead->fresh())
        ->lms_outcome->toBe(LmsOutcome::NotInterested)
        ->lms_milestone->toBe(LmsMilestone::Contacted);

    postLmsEvents(lmsEvent($this->lead, 2, 'lead.follow_up_recorded', ['follow_up_status' => 'Interested']))->assertAccepted();

    expect($this->lead->fresh()->lms_outcome)->toBeNull();
});

it('follows an application to disbursal and never moves a milestone backwards', function () {
    postLmsEvents(['events' => [
        lmsEvent($this->lead, 1, 'application.stage_changed', ['application_id' => 'APP-9', 'field' => 'journey_status', 'value' => 'sanctioned', 'amount' => 450000]),
        lmsEvent($this->lead, 2, 'application.disbursed', ['amount' => 440000, 'lender' => 'Example Bank']),
        lmsEvent($this->lead, 3, 'lead.follow_up_recorded', ['follow_up_status' => 'Call Back']),
    ]])->assertAccepted();

    $lead = $this->lead->fresh();

    expect($lead->lms_milestone)->toBe(LmsMilestone::Disbursed)
        ->and((float) $lead->lmsState->approved_amount)->toBe(450000.0)
        ->and((float) $lead->lmsState->disbursed_amount)->toBe(440000.0)
        ->and($lead->lmsState->lender)->toBe('Example Bank')
        ->and($lead->lmsState->lms_application_id)->toBe('APP-9');
});

it('counts a lead as disbursed only from the disbursal status', function () {
    postLmsEvents(lmsEvent($this->lead, 1, 'application.stage_changed', ['field' => 'disbursal_status', 'value' => 'on_hold']))->assertAccepted();

    expect($this->lead->fresh())
        ->lms_milestone->not->toBe(LmsMilestone::Disbursed)
        ->lms_outcome->toBe(LmsOutcome::OnHold);
});

it('rejects events for leads FynnHub does not know and raises an alert', function () {
    $event = lmsEvent($this->lead, 1, 'lead.assigned');
    $event['central_lead_id'] = (string) Str::ulid();

    postLmsEvents($event)->assertAccepted();

    expect(InboundMessage::query()->sole()->status)->toBe(InboundStatus::Rejected)
        ->and(Alert::query()->where('key', 'lms.unknown_lead')->exists())->toBeTrue();
});

it('answers 422 when no event in the request is valid', function () {
    postLmsEvents(['events' => [['event_type' => 'lead.assigned']]])
        ->assertUnprocessable()
        ->assertJsonPath('rejected.0.index', 0);
});

it('only accepts events from the LMS key', function () {
    $website = issueApiClient(ApiClientKind::Website, LeadSource::factory()->website()->create());

    signedRequest($website, 'POST', '/api/v1/lms/events', lmsEvent($this->lead, 1, 'lead.assigned'))->assertForbidden();
});
