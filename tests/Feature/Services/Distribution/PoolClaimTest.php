<?php

use App\Enums\AssignmentStatus;
use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\IntegrationProvider;
use App\Enums\PoolEntryStatus;
use App\Jobs\SendOutboundDelivery;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LmsEmployee;
use App\Models\OutboundDelivery;
use App\Models\Workspace;
use App\Services\Distribution\DistributionEngine;
use App\Services\Distribution\LeadDistributor;
use App\Services\Distribution\PoolClaimService;
use App\Services\Outbound\DeliveryProcessor;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(LazilyRefreshDatabase::class);

/**
 * A lead routed to the pool and delivered to the simulated LMS.
 */
function pooledLead(): Lead
{
    $lead = Lead::factory()->create();
    app(DeliveryProcessor::class)->process(app(LeadDistributor::class)->queue($lead)->getKey());

    return $lead;
}

function claimPoolLead(Lead $lead, string $lmsEmployeeId): ?string
{
    $result = app(PoolClaimService::class)->claim($lead->central_lead_id, $lmsEmployeeId, 'Employee '.$lmsEmployeeId);

    return $result->won ? null : $result->reason;
}

/**
 * The simulated LMS with employees E-1 (Ana) and E-2 (Ben).
 */
function simulatedLmsWithTwoEmployees(): void
{
    connectLms(IntegrationProvider::Simulated);

    foreach (['E-1' => 'Ana', 'E-2' => 'Ben'] as $id => $name) {
        LmsEmployee::query()->create(['lms_employee_id' => $id, 'name' => $name]);
    }
}

it('asks the LMS to assign the claimer and records its confirmation', function () {
    simulatedLmsWithTwoEmployees();
    DistributionPolicy::factory()->openPool()->create();
    $lead = pooledLead();

    expect(claimPoolLead($lead, 'E-2'))->toBeNull()
        ->and(OutboundDelivery::query()->where('event', 'lead.assign')->sole()->payload)->toMatchArray(['mode' => 'requested', 'lms_employee_id' => 'E-2', 'strategy' => 'open_pool'])
        ->and($lead->distributionDecisions()->sole())
        ->outcome->toBe(DecisionOutcome::Confirmed)
        ->confirmed_lms_employee_id->toBe('E-2')
        ->and($lead->poolEntries()->sole())
        ->status->toBe(PoolEntryStatus::Claimed)
        ->claimed_by_lms_employee_id->toBe('E-2')
        ->and($lead->fresh())
        ->assignment_status->toBe(AssignmentStatus::Confirmed)
        ->lmsState->assignee_lms_id->toBe('E-2');
});

it('refuses a claim on a lead someone else claimed first', function () {
    simulatedLmsWithTwoEmployees();
    DistributionPolicy::factory()->openPool()->create();
    $lead = pooledLead();
    claimPoolLead($lead, 'E-1');

    expect(claimPoolLead($lead, 'E-2'))->toBe('already_claimed');
});

it('refuses a claim after the claim window', function () {
    simulatedLmsWithTwoEmployees();
    DistributionPolicy::factory()->openPool(claimWindowMinutes: 10)->create();
    $lead = pooledLead();

    $this->travel(10)->minutes();

    expect(claimPoolLead($lead, 'E-1'))->toBe('expired')
        ->and($lead->poolEntries()->sole()->status)->toBe(PoolEntryStatus::Open);
});

it('refuses claims past the employee\'s daily limit', function () {
    simulatedLmsWithTwoEmployees();
    DistributionPolicy::factory()->openPool(dailyClaimLimit: 1)->create();
    $first = pooledLead();
    $second = pooledLead();

    expect(claimPoolLead($first, 'E-1'))->toBeNull()
        ->and(claimPoolLead($second, 'E-1'))->toBe('daily_limit')
        ->and(claimPoolLead($second, 'E-2'))->toBeNull();
});

it('refuses claims while too many of the employee\'s claims wait for the LMS', function () {
    simulatedLmsWithTwoEmployees();
    DistributionPolicy::factory()->openPool(maxPendingClaims: 1)->create();
    $first = pooledLead();
    $second = pooledLead();
    Queue::fake([SendOutboundDelivery::class]);

    expect(claimPoolLead($first, 'E-1'))->toBeNull()
        ->and(claimPoolLead($second, 'E-1'))->toBe('pending_limit');

    Queue::assertPushed(SendOutboundDelivery::class, 1);
});

it('sends leads nobody claimed to the fallback when the window ends', function () {
    simulatedLmsWithTwoEmployees();
    DistributionPolicy::factory()->openPool(claimWindowMinutes: 15)->fallback(DistributionStrategy::Fcfs)->create();
    $unclaimed = pooledLead();
    $claimed = pooledLead();
    claimPoolLead($claimed, 'E-2');

    $this->travel(16)->minutes();
    $this->artisan('fynnhub:distribution-expire-pools')->assertSuccessful();

    expect($unclaimed->poolEntries()->sole()->status)->toBe(PoolEntryStatus::Expired)
        ->and($unclaimed->distributionDecisions()->orderBy('id')->get()->map(fn ($decision): array => [$decision->strategy, $decision->outcome, $decision->confirmed_lms_employee_id])->all())->toBe([
            [DistributionStrategy::OpenPool, DecisionOutcome::Expired, null],
            [DistributionStrategy::Fcfs, DecisionOutcome::Confirmed, 'E-1'],
        ])
        ->and($claimed->poolEntries()->sole()->status)->toBe(PoolEntryStatus::Claimed);
});

it('tells the LMS about a fallback decided while the lead was still on its way', function () {
    connectLms();
    DistributionPolicy::factory()->openPool(claimWindowMinutes: 15)->create();
    Http::preventStrayRequests();
    Http::fake([
        'https://lms.example.test/api/fynnhub/v1/leads' => Http::sequence()
            ->push(['message' => 'Busy'], 503)
            ->push(['accepted' => true, 'lms_record_id' => '4512'], 201),
        'https://lms.example.test/api/fynnhub/v1/leads/*/assignment' => Http::response(['assigned' => true, 'assignee' => ['lms_employee_id' => 'E-9', 'name' => 'Isha']]),
    ]);
    $lead = Lead::factory()->create();
    $delivery = app(LeadDistributor::class)->queue($lead);
    app(DeliveryProcessor::class)->process($delivery->getKey());

    $this->travel(16)->minutes();
    $this->artisan('fynnhub:distribution-expire-pools')->assertSuccessful();
    app(DeliveryProcessor::class)->process($delivery->getKey());

    expect($delivery->fresh()->payload['assignment']['mode'])->toBe('pool')
        ->and($lead->distributionDecisions()->orderBy('id')->get()->map(fn ($decision): array => [$decision->strategy, $decision->outcome])->all())->toBe([
            [DistributionStrategy::OpenPool, DecisionOutcome::Expired],
            [DistributionStrategy::LmsDirect, DecisionOutcome::Confirmed],
        ])
        ->and($lead->fresh()->lmsState->assignee_lms_id)->toBe('E-9');
});

it('counts a claimer\'s limits apart from an employee with the same id in another LMS', function (array $limits, string $refusal) {
    $client = Workspace::factory()->create();
    connectLms();
    connectLms(attributes: ['workspace_id' => $client->id]);
    DistributionPolicy::factory()->openPool(...$limits)->create();
    Queue::fake([SendOutboundDelivery::class]);
    [$own, $first, $second] = collect([null, $client->id, $client->id])
        ->map(fn (?int $workspaceId): Lead => tap(Lead::factory()->create($workspaceId === null ? [] : ['workspace_id' => $workspaceId]), fn (Lead $lead) => app(DistributionEngine::class)->route($lead)))
        ->all();

    expect(claimPoolLead($own, '7'))->toBeNull();

    TenantContext::restrictToWorkspaces([$client->id]);

    expect(claimPoolLead($first, '7'))->toBeNull()
        ->and(claimPoolLead($second, '7'))->toBe($refusal);
})->with([
    'a day' => [['dailyClaimLimit' => 1], 'daily_limit'],
    'waiting for the LMS' => [['maxPendingClaims' => 1], 'pending_limit'],
]);

it('counts an employee\'s claims on every client\'s leads of their LMS, also for a caller limited to one client', function () {
    $client = Workspace::factory()->create();
    connectLms();
    DistributionPolicy::factory()->openPool(dailyClaimLimit: 1)->create();
    Queue::fake([SendOutboundDelivery::class]);
    [$elsewhere, $lead] = [Lead::factory()->create(), Lead::factory()->create(['workspace_id' => $client->id])];
    app(DistributionEngine::class)->route($elsewhere);
    app(DistributionEngine::class)->route($lead);
    claimPoolLead($elsewhere, '7');

    TenantContext::restrictToWorkspaces([$client->id]);

    expect(claimPoolLead($lead, '7'))->toBe('daily_limit');
});

it('lets a caller limited to a client without its own LMS see the leads the organization\'s LMS holds for that client', function () {
    $client = Workspace::factory()->create();
    connectLms();
    $held = Lead::factory()->create(['workspace_id' => $client->id, 'lms_record_id' => '12']);
    $new = Lead::factory()->create(['workspace_id' => $client->id]);
    Lead::factory()->create();

    TenantContext::restrictToWorkspaces([$client->id]);

    expect(app(PoolClaimService::class)->leadsOfCaller()->orderBy('id')->pluck('id')->all())->toBe([$held->id, $new->id]);
});

it('names the claimer in the directory of the lead\'s own LMS', function () {
    $client = Workspace::factory()->create();
    connectLms(IntegrationProvider::Simulated);
    connectLms(IntegrationProvider::Simulated, ['workspace_id' => $client->id]);
    DistributionPolicy::factory()->openPool()->create();

    foreach ([0, $client->id] as $scope) {
        LmsEmployee::query()->create(['lms_scope' => $scope, 'lms_employee_id' => '7', 'name' => 'Before']);
    }

    $lead = Lead::factory()->create(['workspace_id' => $client->id]);
    app(DistributionEngine::class)->route($lead);
    $decision = $lead->distributionDecisions()->sole();
    app(DistributionEngine::class)->assignmentReported($lead, '7', 'After');

    expect($decision->fresh()->outcome)->toBe(DecisionOutcome::Confirmed)
        ->and(LmsEmployee::query()->orderBy('lms_scope')->pluck('name')->all())->toBe(['Before', 'After']);
});
