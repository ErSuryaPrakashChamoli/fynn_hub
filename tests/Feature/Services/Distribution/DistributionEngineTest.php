<?php

use App\Enums\ApiClientKind;
use App\Enums\AssignmentStatus;
use App\Enums\DecisionOutcome;
use App\Enums\DeliveryStatus;
use App\Enums\DistributionStrategy;
use App\Enums\IntegrationProvider;
use App\Enums\PoolEntryStatus;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\DistributionDecision;
use App\Models\DistributionPolicy;
use App\Models\IntegrationConnection;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Models\Organization;
use App\Models\OutboundDelivery;
use App\Models\User;
use App\Services\Distribution\DistributionEngine;
use App\Services\Distribution\LeadDistributor;
use App\Services\Distribution\RandomSource;
use App\Services\Outbound\DeliveryProcessor;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Factories\DistributionPolicyFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * Employees E-1, E-2, … in the order given.
 */
function hireLmsEmployees(string ...$names): void
{
    foreach (array_values($names) as $index => $name) {
        LmsEmployee::query()->create(['lms_employee_id' => 'E-'.($index + 1), 'name' => $name, 'last_seen_at' => now()]);
    }
}

/**
 * The simulated LMS, with its capacity settings.
 *
 * @param  array{unavailable?: list<string>, max_active_leads?: int, daily_limit?: int}  $simulation
 */
function connectSimulatedLms(array $simulation = []): IntegrationConnection
{
    return tap(connectLms(IntegrationProvider::Simulated))->update(['settings' => ['simulation' => $simulation]]);
}

function markLmsEmployeesUnavailable(string ...$ids): void
{
    IntegrationConnection::query()->sole()->update(['settings' => ['simulation' => ['unavailable' => $ids]]]);
}

/**
 * Puts the lead in the outbox, as intake does.
 */
function queueForLms(Lead $lead): OutboundDelivery
{
    return app(LeadDistributor::class)->queue($lead);
}

/**
 * Routes the lead now, as the first send would, for tests that change the
 * LMS between routing and its answer.
 */
function routeLead(Lead $lead): void
{
    app(DistributionEngine::class)->route($lead);
}

/**
 * Sends a queued lead to the LMS (routing it first if needed); assignment
 * requests that follow run on the sync queue.
 */
function sendToLms(OutboundDelivery $delivery): OutboundDelivery
{
    return app(DeliveryProcessor::class)->process($delivery->getKey());
}

/**
 * @return list<array{0: DistributionStrategy, 1: DecisionOutcome, 2: ?string}>
 */
function decisionTrail(Lead $lead): array
{
    return $lead->distributionDecisions()->orderBy('id')->get()
        ->map(fn (DistributionDecision $decision): array => [$decision->strategy, $decision->outcome, $decision->requested_lms_employee_id])
        ->all();
}

it('routes a lead when it is first sent, not while it is received', function () {
    connectSimulatedLms();
    hireLmsEmployees('Ana');
    DistributionPolicy::factory()->fcfs()->create();
    $lead = Lead::factory()->create();

    $delivery = queueForLms($lead);

    expect($lead->distributionDecisions()->exists())->toBeFalse();

    sendToLms($delivery);

    expect(decisionTrail($lead))->toBe([[DistributionStrategy::Fcfs, DecisionOutcome::Confirmed, 'E-1']]);
});

it('lets the LMS assign by its own rules when no policy applies', function () {
    connectSimulatedLms();
    $lead = Lead::factory()->create();

    $delivery = sendToLms(queueForLms($lead));

    expect(decisionTrail($lead))->toBe([[DistributionStrategy::LmsDirect, DecisionOutcome::LeftToLms, null]])
        ->and($delivery->payload['assignment'])->toBe(['mode' => 'lms'])
        ->and($lead->fresh()->assignment_status)->toBe(AssignmentStatus::LeftToLms);
});

it('ignores the distribution policies of other organizations', function () {
    connectSimulatedLms();
    hireLmsEmployees('Ana');
    TenantContext::run(Organization::factory()->create(), fn () => DistributionPolicy::factory()->fcfs()->create());
    $lead = Lead::factory()->create();

    sendToLms(queueForLms($lead));

    expect(decisionTrail($lead))->toBe([[DistributionStrategy::LmsDirect, DecisionOutcome::LeftToLms, null]]);
});

it('requests the employee who has waited longest and records the LMS confirmation', function () {
    connectSimulatedLms();
    hireLmsEmployees('Ana', 'Ben');
    DistributionPolicy::factory()->fcfs()->create();
    sendToLms(queueForLms(Lead::factory()->create()));
    $lead = Lead::factory()->create();

    $delivery = sendToLms(queueForLms($lead));

    expect($delivery->payload['assignment'])->toMatchArray(['mode' => 'requested', 'requested_lms_employee_id' => 'E-2', 'strategy' => 'fcfs'])
        ->and($lead->distributionDecisions()->sole())
        ->outcome->toBe(DecisionOutcome::Confirmed)
        ->confirmed_lms_employee_id->toBe('E-2')
        ->and($lead->fresh())
        ->assignment_status->toBe(AssignmentStatus::Confirmed)
        ->lmsState->assignee_lms_id->toBe('E-2')
        ->lmsState->assignee_name->toBe('Ben');
});

it('asks for the next employee when the LMS refuses the requested one', function (DistributionPolicyFactory $policy, DistributionStrategy $strategy) {
    connectSimulatedLms(['unavailable' => ['E-2']]);
    hireLmsEmployees('Ana', 'Ben');
    $policy->create();
    $lead = Lead::factory()->create();
    routeLead($lead);
    markLmsEmployeesUnavailable('E-1');

    sendToLms(queueForLms($lead));

    $retry = $lead->distributionDecisions()->latest('id')->first();

    expect(decisionTrail($lead))->toBe([
        [$strategy, DecisionOutcome::Rejected, 'E-1'],
        [$strategy, DecisionOutcome::Confirmed, 'E-2'],
    ])
        ->and(collect($retry->candidates)->pluck('excluded', 'lms_employee_id')->all())->toBe(['E-1' => true, 'E-2' => false])
        ->and(OutboundDelivery::query()->where('event', 'lead.assign')->sole())
        ->idempotency_key->toBe('fynnhub:'.$lead->central_lead_id.':assign:'.$retry->getKey())
        ->status->toBe(DeliveryStatus::Delivered)
        ->payload->toMatchArray(['mode' => 'requested', 'lms_employee_id' => 'E-2'])
        ->and($lead->fresh()->assignment_status)->toBe(AssignmentStatus::Confirmed);
})->with([
    'first come first served' => [fn (): DistributionPolicyFactory => DistributionPolicy::factory()->fcfs(), DistributionStrategy::Fcfs],
    'the weighted draw' => [fn (): DistributionPolicyFactory => DistributionPolicy::factory()->weighted(['capacity_headroom' => 100]), DistributionStrategy::Weighted],
]);

it('lets the LMS choose once the policy\'s attempts are used up', function () {
    connectSimulatedLms();
    hireLmsEmployees('Ana', 'Ben');
    DistributionPolicy::factory()->fcfs()->create(['settings' => ['max_attempts' => 1]]);
    $lead = Lead::factory()->create();
    routeLead($lead);
    markLmsEmployeesUnavailable('E-1');

    sendToLms(queueForLms($lead));

    expect(decisionTrail($lead))->toBe([
        [DistributionStrategy::Fcfs, DecisionOutcome::Rejected, 'E-1'],
        [DistributionStrategy::LmsDirect, DecisionOutcome::Confirmed, null],
    ])
        ->and($lead->distributionDecisions()->latest('id')->first()->confirmed_lms_employee_id)->toBe('E-2')
        ->and(OutboundDelivery::query()->where('event', 'lead.assign')->sole()->payload['mode'])->toBe('auto');
});

it('flags the lead and alerts when nobody can take it', function () {
    connectSimulatedLms();
    hireLmsEmployees('Ana');
    DistributionPolicy::factory()->fcfs()->create();
    $lead = Lead::factory()->create();
    routeLead($lead);
    markLmsEmployeesUnavailable('E-1');

    sendToLms(queueForLms($lead));

    expect(decisionTrail($lead))->toBe([
        [DistributionStrategy::Fcfs, DecisionOutcome::Rejected, 'E-1'],
        [DistributionStrategy::Fcfs, DecisionOutcome::NoCandidate, null],
        [DistributionStrategy::LmsDirect, DecisionOutcome::Rejected, null],
    ])
        ->and($lead->fresh()->assignment_status)->toBe(AssignmentStatus::Unassigned)
        ->and(Alert::query()->where('key', 'distribution.unassigned')->exists())->toBeTrue();
});

it('publishes the lead to the fallback pool when nobody has capacity', function (DistributionPolicyFactory $policy, DistributionStrategy $strategy) {
    connectSimulatedLms(['unavailable' => ['E-1']]);
    hireLmsEmployees('Ana');
    $policy->fallback(DistributionStrategy::OpenPool)->create();
    $lead = Lead::factory()->create();
    $this->freezeSecond();

    $delivery = sendToLms(queueForLms($lead));

    expect(decisionTrail($lead))->toBe([
        [$strategy, DecisionOutcome::NoCandidate, null],
        [DistributionStrategy::OpenPool, DecisionOutcome::Pooled, null],
    ])
        ->and(collect($lead->distributionDecisions()->oldest('id')->first()->candidates)->pluck('has_capacity', 'lms_employee_id')->all())->toBe(['E-1' => false])
        ->and($lead->poolEntries()->sole())
        ->status->toBe(PoolEntryStatus::Open)
        ->expires_at->toEqual(now()->addMinutes(15))
        ->and($delivery->payload['assignment'])->toMatchArray(['mode' => 'pool', 'pool_expires_at' => now()->addMinutes(15)->toIso8601String()]);
})->with([
    'first come first served' => [fn (): DistributionPolicyFactory => DistributionPolicy::factory()->fcfs(), DistributionStrategy::Fcfs],
    'the weighted draw' => [fn (): DistributionPolicyFactory => DistributionPolicy::factory()->weighted(), DistributionStrategy::Weighted],
]);

it('records the team the LMS lists each known employee in', function () {
    connectLms()->update(['settings' => ['assignment_api' => true]]);
    DistributionPolicy::factory()->fcfs()->create();
    LmsEmployee::query()->create(['lms_employee_id' => 'E-1', 'name' => 'Ana']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E-2', 'name' => 'Ben', 'team' => 'Old team']);
    LmsEmployee::query()->create(['lms_employee_id' => 'E-3', 'name' => 'Cai', 'team' => 'North']);
    Http::preventStrayRequests();
    Http::fake([
        'https://lms.example.test/api/fynnhub/v1/assignment-candidates*' => Http::response(['candidates' => [
            ['lms_employee_id' => 'E-1', 'name' => 'Ana', 'team' => ' North '],
            ['lms_employee_id' => 'E-2', 'name' => 'Ben'],
            ['lms_employee_id' => 'E-3', 'name' => 'Cai', 'team' => 'South'],
            ['lms_employee_id' => 'E-9', 'name' => 'New joiner', 'team' => 'East'],
        ]]),
        'https://lms.example.test/api/fynnhub/v1/leads' => Http::response([
            'accepted' => true,
            'lms_record_id' => '4514',
            'assignment' => ['status' => 'assigned', 'assignee' => ['lms_employee_id' => 'E-2', 'name' => 'Ben']],
        ], 201),
    ]);

    sendToLms(queueForLms(Lead::factory()->create()));

    expect(LmsEmployee::query()->orderBy('lms_employee_id')->pluck('team', 'lms_employee_id')->all())->toBe(['E-1' => 'North', 'E-2' => 'Old team', 'E-3' => 'South']);
});

it('lets the LMS assign when every free employee scores zero, keeping the list with who had room', function () {
    connectLms()->update(['settings' => ['assignment_api' => true]]);
    DistributionPolicy::factory()->weighted(['lms_rating' => 100])->state(fn (array $attributes): array => ['settings' => [...$attributes['settings'], 'minimum_score' => 0]])->create();
    Http::preventStrayRequests();
    Http::fake([
        'https://lms.example.test/api/fynnhub/v1/assignment-candidates*' => Http::response(['candidates' => [
            ['lms_employee_id' => 'E-1', 'name' => 'Ana', 'rating' => 0, 'active_leads' => 0, 'max_active_leads' => 10],
            ['lms_employee_id' => 'E-2', 'name' => 'Ben', 'rating' => 90, 'available' => false],
        ]]),
        'https://lms.example.test/api/fynnhub/v1/leads' => Http::response(['accepted' => true, 'lms_record_id' => '4513'], 201),
    ]);
    $lead = Lead::factory()->create();

    sendToLms(queueForLms($lead));

    expect($lead->distributionDecisions()->oldest('id')->first())
        ->strategy->toBe(DistributionStrategy::Weighted)
        ->outcome->toBe(DecisionOutcome::NoCandidate)
        ->reason->toBe('Every eligible employee scored zero (full or not ramped up).')
        ->and(collect($lead->distributionDecisions()->oldest('id')->first()->candidates)->pluck('has_capacity', 'lms_employee_id')->all())->toBe(['E-1' => true, 'E-2' => false]);
});

it('draws an employee by performance weight and keeps every chance it computed, with the employees who had no room', function () {
    connectLms()->update(['settings' => ['assignment_api' => true]]);
    DistributionPolicy::factory()->weighted(['lms_rating' => 100])->create();
    app()->instance(RandomSource::class, new class implements RandomSource
    {
        public function fraction(): float
        {
            return 0.85;
        }
    });
    Http::preventStrayRequests();
    Http::fake([
        'https://lms.example.test/api/fynnhub/v1/assignment-candidates*' => Http::response(['candidates' => [
            ['lms_employee_id' => 'E-1', 'name' => 'Ana', 'rating' => 80, 'active_leads' => 0, 'max_active_leads' => 10],
            ['lms_employee_id' => 'E-2', 'name' => 'Ben', 'rating' => 20, 'active_leads' => 0, 'max_active_leads' => 10],
            ['lms_employee_id' => 'E-3', 'name' => 'Cai', 'rating' => 95, 'available' => false],
        ]]),
        'https://lms.example.test/api/fynnhub/v1/leads' => Http::response([
            'accepted' => true,
            'lms_record_id' => '4512',
            'assignment' => ['status' => 'assigned', 'assignee' => ['lms_employee_id' => 'E-2', 'name' => 'Ben']],
        ], 201),
    ]);
    $lead = Lead::factory()->create();

    sendToLms(queueForLms($lead));

    $decision = $lead->distributionDecisions()->sole();

    expect($decision)
        ->strategy->toBe(DistributionStrategy::Weighted)
        ->outcome->toBe(DecisionOutcome::Confirmed)
        ->requested_lms_employee_id->toBe('E-2')
        ->and((float) $decision->probability)->toBe(20.0)
        ->and(collect($decision->candidates)->pluck('probability', 'lms_employee_id')->all())->toEqual(['E-1' => 80, 'E-2' => 20, 'E-3' => null])
        ->and(collect($decision->candidates)->pluck('has_capacity', 'lms_employee_id')->all())->toBe(['E-1' => true, 'E-2' => true, 'E-3' => false]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://lms.example.test/api/fynnhub/v1/leads'
        && $request['assignment']['mode'] === 'requested'
        && $request['assignment']['requested_lms_employee_id'] === 'E-2');
});

it('lets the LMS assign when the LMS offers no assignment API', function () {
    connectLms();
    DistributionPolicy::factory()->fcfs()->create();
    Http::preventStrayRequests();
    Http::fake(['https://lms.example.test/api/fynnhub/v1/leads' => Http::response(['accepted' => true, 'lms_record_id' => '4512'], 201)]);
    $lead = Lead::factory()->create();

    $delivery = sendToLms(queueForLms($lead));

    expect(decisionTrail($lead))->toBe([
        [DistributionStrategy::Fcfs, DecisionOutcome::Unavailable, null],
        [DistributionStrategy::LmsDirect, DecisionOutcome::LeftToLms, null],
    ])
        ->and($lead->distributionDecisions()->orderBy('id')->first()->reason)->toContain('contract L6')
        ->and($delivery->payload['assignment'])->toBe(['mode' => 'lms']);

    Http::assertSentCount(1);
});

it('settles the request by the LMS\'s assignment event', function (string $assigneeId, DecisionOutcome $outcome) {
    connectSimulatedLms();
    hireLmsEmployees('Ana');
    DistributionPolicy::factory()->fcfs()->create();
    $lead = Lead::factory()->create();
    routeLead($lead);
    $event = jsonFixture('lms/lead_assigned', ['CENTRAL_LEAD_ID' => $lead->central_lead_id]);
    $event['data']['assignee']['lms_employee_id'] = $assigneeId;

    signedRequest(issueApiClient(ApiClientKind::Lms), 'POST', '/api/v1/lms/events', $event)->assertAccepted();

    expect($lead->distributionDecisions()->sole())
        ->outcome->toBe($outcome)
        ->confirmed_lms_employee_id->toBe($assigneeId)
        ->and($lead->fresh()->assignment_status)->toBe(AssignmentStatus::Confirmed);
})->with([
    'the requested employee' => ['E-1', DecisionOutcome::Confirmed],
    'someone else' => ['E-104', DecisionOutcome::Overridden],
]);

it('holds odd-hour leads until the next working morning that is not a holiday', function () {
    $this->organization->update(['timezone' => 'Asia/Kolkata', 'settings' => ['holidays' => ['2026-12-25']]]);
    DistributionPolicy::factory()->create([
        'strategy' => DistributionStrategy::OddHourPool,
        'settings' => ['max_attempts' => 3, 'claim_window_minutes' => 15, 'release_at' => '09:30', 'max_pending_claims' => 3],
    ]);
    $this->travelTo(CarbonImmutable::parse('2026-12-24 22:10', 'Asia/Kolkata'));
    $lead = Lead::factory()->create();

    routeLead($lead);

    expect($lead->poolEntries()->sole())
        ->pool->toBe('odd_hour')
        ->expires_at->toEqual(CarbonImmutable::parse('2026-12-26 09:30', 'Asia/Kolkata'));
});

it('releases odd-hour leads on the next working day, when work starts unless the policy says otherwise', function (array $settings, string $release) {
    $this->organization->update(['timezone' => 'Asia/Kolkata', 'settings' => ['working_hours' => ['days' => [1, 2, 3, 4, 5], 'from' => '10:00', 'to' => '19:00']]]);
    DistributionPolicy::factory()->create(['strategy' => DistributionStrategy::OddHourPool, 'settings' => ['max_attempts' => 3, 'claim_window_minutes' => 15, 'max_pending_claims' => 3, ...$settings]]);
    $this->travelTo(CarbonImmutable::parse('2026-12-18 22:10', 'Asia/Kolkata'));
    $lead = Lead::factory()->create();

    routeLead($lead);

    expect($lead->poolEntries()->sole()->expires_at)->toEqual(CarbonImmutable::parse($release, 'Asia/Kolkata'));
})->with([
    'the policy\'s own time' => [['release_at' => '08:15'], '2026-12-21 08:15'],
    'no time of its own' => [[], '2026-12-21 10:00'],
]);

it('asks the LMS for the employee a member chose and records the request and its reason', function () {
    connectSimulatedLms();
    hireLmsEmployees('Ana', 'Ben');
    $lead = Lead::factory()->create();
    sendToLms(queueForLms($lead));
    $member = User::factory()->admin()->create(['name' => 'Meera']);

    app(DistributionEngine::class)->requestManually($lead->fresh(), 'E-2', 'Ben', $member, 'Customer asked for a Tamil speaker');

    expect(decisionTrail($lead))->toBe([
        [DistributionStrategy::LmsDirect, DecisionOutcome::LeftToLms, null],
        [DistributionStrategy::Manual, DecisionOutcome::Confirmed, 'E-2'],
    ])
        ->and($lead->fresh()->lmsState->assignee_lms_id)->toBe('E-2')
        ->and($lead->distributionDecisions()->where('strategy', DistributionStrategy::Manual)->sole()->reason)->toBe('Requested by Meera: Customer asked for a Tamil speaker')
        ->and(AuditLog::query()->where('action', 'distribution.manual_request')->sole())
        ->user_id->toBe($member->id)
        ->properties->reason->toBe('Customer asked for a Tamil speaker');
});

it('asks again, confirming nothing, when the LMS does not say whether it assigned the lead', function () {
    connectLms();
    Http::fake(['https://lms.example.test/api/fynnhub/v1/leads/*/assignment' => Http::sequence()
        ->push(['message' => 'ok'])
        ->push(['assigned' => true, 'assignee' => ['lms_employee_id' => 'E-2', 'name' => 'Ben']]),
    ]);
    $lead = Lead::factory()->delivered()->create();

    app(DistributionEngine::class)->requestManually($lead, 'E-2', 'Ben', User::factory()->admin()->create(), 'Customer asked for Ben');
    $delivery = $lead->deliveries()->where('event', 'lead.assign')->sole();

    expect($delivery->status)->toBe(DeliveryStatus::Retrying)
        ->and(decisionTrail($lead))->toBe([[DistributionStrategy::Manual, DecisionOutcome::Requested, 'E-2']]);

    $this->travelTo($delivery->next_attempt_at);
    sendToLms($delivery);

    expect(decisionTrail($lead))->toBe([[DistributionStrategy::Manual, DecisionOutcome::Confirmed, 'E-2']]);
});

it('refuses a manual request without a reason', function () {
    connectSimulatedLms();
    $lead = Lead::factory()->create();
    sendToLms(queueForLms($lead));

    expect(fn () => app(DistributionEngine::class)->requestManually($lead->fresh(), 'E-1', 'Ana', User::factory()->admin()->create(), '   '))
        ->toThrow(ValidationException::class, 'Give the reason for overriding the distribution policy.');

    expect($lead->distributionDecisions()->where('strategy', DistributionStrategy::Manual)->exists())->toBeFalse();
});

it('flags the lead again when the LMS refuses a manual request', function () {
    connectSimulatedLms(['unavailable' => ['E-1']]);
    hireLmsEmployees('Ana', 'Ben');
    $lead = Lead::factory()->create();
    sendToLms(queueForLms($lead));

    app(DistributionEngine::class)->requestManually($lead->fresh(), 'E-1', 'Ana', User::factory()->admin()->create(), 'Ana knows this customer');

    expect($lead->fresh()->assignment_status)->toBe(AssignmentStatus::Unassigned)
        ->and($lead->distributionDecisions()->latest('id')->first())
        ->strategy->toBe(DistributionStrategy::Manual)
        ->outcome->toBe(DecisionOutcome::Rejected);
});

it('refuses a manual request before the LMS holds the lead', function () {
    connectSimulatedLms();
    $lead = Lead::factory()->create();
    queueForLms($lead);

    expect(fn () => app(DistributionEngine::class)->requestManually($lead->fresh(), 'E-1', 'Ana', User::factory()->admin()->create(), 'Ana knows this customer'))
        ->toThrow(ValidationException::class, 'The lead must reach the LMS before it can be assigned.');
});

it('requests only employees the LMS lists in the policy\'s teams', function (DistributionPolicyFactory $policy) {
    connectSimulatedLms(['teams' => ['E-1' => 'North', 'E-2' => 'South', 'E-3' => ' south '], 'unavailable' => ['E-3']]);
    hireLmsEmployees('Ana', 'Ben', 'Cai');
    $policy->teams(['SOUTH'])->create();
    $lead = Lead::factory()->create();

    sendToLms(queueForLms($lead));

    expect($lead->distributionDecisions()->sole())
        ->outcome->toBe(DecisionOutcome::Confirmed)
        ->requested_lms_employee_id->toBe('E-2')
        ->and(collect($lead->distributionDecisions()->sole()->candidates)->pluck('lms_employee_id')->all())->toContain('E-2')->not->toContain('E-1');
})->with([
    'first come first served' => [fn (): DistributionPolicyFactory => DistributionPolicy::factory()->fcfs()],
    'the weighted draw' => [fn (): DistributionPolicyFactory => DistributionPolicy::factory()->weighted(['capacity_headroom' => 100])],
]);

it('falls back, saying why, when no employee of the policy\'s teams is free', function (DistributionPolicyFactory $policy, DistributionStrategy $strategy) {
    connectSimulatedLms(['teams' => ['E-1' => 'North', 'E-2' => 'South'], 'unavailable' => ['E-2']]);
    hireLmsEmployees('Ana', 'Ben');
    $policy->teams(['South'])->fallback(DistributionStrategy::OpenPool)->create();
    $lead = Lead::factory()->create();

    sendToLms(queueForLms($lead));

    expect(decisionTrail($lead))->toBe([
        [$strategy, DecisionOutcome::NoCandidate, null],
        [DistributionStrategy::OpenPool, DecisionOutcome::Pooled, null],
    ])
        ->and($lead->distributionDecisions()->orderBy('id')->first()->reason)->toBe('No eligible employee of the teams South has free capacity. 1 other eligible employee is not in these teams.');
})->with([
    'first come first served' => [fn (): DistributionPolicyFactory => DistributionPolicy::factory()->fcfs(), DistributionStrategy::Fcfs],
    'the weighted draw' => [fn (): DistributionPolicyFactory => DistributionPolicy::factory()->weighted(['capacity_headroom' => 100]), DistributionStrategy::Weighted],
]);
