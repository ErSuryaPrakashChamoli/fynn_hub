<?php

use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\LmsMilestone;
use App\Enums\LmsOutcome;
use App\Enums\PoolEntryStatus;
use App\Models\DistributionDecision;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadPoolEntry;
use App\Models\LmsEmployee;
use App\Models\Workspace;
use App\Services\Reports\DistributionReport;
use App\Services\Reports\ReportFilters;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

uses(LazilyRefreshDatabase::class);

function routingDecision(DistributionStrategy $strategy, DecisionOutcome $outcome, ?string $employee = null, array $attributes = []): DistributionDecision
{
    return DistributionDecision::query()->create([
        'lead_id' => $attributes['lead_id'] ?? Lead::factory()->create()->id,
        'strategy' => $strategy,
        'outcome' => $outcome,
        'requested_lms_employee_id' => $employee,
        'requested_employee_name' => $employee === null ? null : 'Requested '.$employee,
        'decided_at' => now(),
        ...$attributes,
    ]);
}

/**
 * A lead received in the report's period that the LMS has with an
 * employee, at this step or outcome.
 *
 * @param  array<string, mixed>  $state
 */
function heldLead(?string $employee, ?LmsMilestone $milestone = null, ?LmsOutcome $outcome = null, array $state = [], ?CarbonInterface $receivedAt = null): Lead
{
    $lead = Lead::factory()->create(['lms_milestone' => $milestone, 'lms_outcome' => $outcome, 'received_at' => $receivedAt ?? now()]);
    LeadLmsState::query()->create(['lead_id' => $lead->id, 'assignee_lms_id' => $employee, 'assignee_name' => $employee === null ? null : 'Held by '.$employee, ...$state]);

    return $lead;
}

function poolEntry(PoolEntryStatus $status, ?int $minutesToClaim = null, ?string $claimer = null, array $attributes = []): LeadPoolEntry
{
    return LeadPoolEntry::query()->create([
        'lead_id' => $attributes['lead_id'] ?? Lead::factory()->create()->id,
        'pool' => 'open_pool',
        'status' => $status,
        'opened_at' => now()->subHour(),
        'expires_at' => now()->addHour(),
        'claimed_by_lms_employee_id' => $claimer,
        'claimed_at' => $minutesToClaim === null ? null : now()->subHour()->addMinutes($minutesToClaim),
        ...$attributes,
    ]);
}

it('shows decisions by strategy and outcome, and each employee\'s answers and claims', function () {
    LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'Ravi Kumar']);
    routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Confirmed, 'E1');
    routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Confirmed, 'E1');
    routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Rejected, 'E1');
    routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Overridden, 'E1');
    routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Requested, 'E2');
    routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Claimed, 'E2');
    routingDecision(DistributionStrategy::LmsDirect, DecisionOutcome::LeftToLms);
    routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Confirmed, 'E1', ['decided_at' => now()->subDays(40)]);
    poolEntry(PoolEntryStatus::Claimed, 10, 'E2');
    poolEntry(PoolEntryStatus::Claimed, 5, 'E1', ['opened_at' => now()->subDays(41), 'claimed_at' => now()->subDays(41)]);
    $report = app(DistributionReport::class);
    $filters = ReportFilters::fromArray([]);

    expect($report->byStrategy($filters)->all())->toBe([
        ['strategy' => 'Performance-weighted', 'total' => 4, 'outcomes' => ['claimed' => 1, 'confirmed' => 2, 'rejected' => 1]],
        ['strategy' => 'First come, first served', 'total' => 2, 'outcomes' => ['overridden' => 1, 'requested' => 1]],
        ['strategy' => 'Let the LMS assign', 'total' => 1, 'outcomes' => ['left_to_lms' => 1]],
    ])
        ->and($report->byEmployee($filters)->all())->toBe([
            ['employee' => 'Ravi Kumar', 'requested' => 4, 'confirmed' => 2, 'refused' => 1, 'reassigned' => 1, 'waiting' => 0, 'confirmation_rate' => 50.0, 'median_minutes_to_confirm' => null, 'claims' => 0],
            ['employee' => 'Requested E2', 'requested' => 2, 'confirmed' => 0, 'refused' => 0, 'reassigned' => 0, 'waiting' => 2, 'confirmation_rate' => null, 'median_minutes_to_confirm' => null, 'claims' => 1],
        ]);
});

it('shows the median time from each request to the LMS confirming it', function () {
    foreach ([4, 30, 10] as $minutes) {
        routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Confirmed, 'E1', ['decided_at' => now()->subHour(), 'resolved_at' => now()->subHour()->addMinutes($minutes)]);
    }
    routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Confirmed, 'E1');
    routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Rejected, 'E1', ['resolved_at' => now()->addMinutes(1)]);
    routingDecision(DistributionStrategy::Weighted, DecisionOutcome::Confirmed, 'E1', ['decided_at' => now()->subDays(40), 'resolved_at' => now()->subDays(40)->addMinutes(100)]);
    routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Overridden, 'E2', ['resolved_at' => now()->addMinutes(2)]);

    expect(app(DistributionReport::class)->byEmployee(ReportFilters::fromArray([]))->pluck('median_minutes_to_confirm', 'employee')->all())
        ->toBe(['Requested E1' => 10.0, 'Requested E2' => null]);
});

it('shows each employee\'s capacity in the lists the LMS gave when leads were routed', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'UTC'));
    LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'Ravi Kumar']);
    $listed = fn (CarbonImmutable $at, array $candidates): DistributionDecision => routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Confirmed, attributes: ['decided_at' => $at, 'candidates' => $candidates]);
    $listed(now()->toImmutable(), [
        ['lms_employee_id' => 'E1', 'name' => 'Ravi', 'active_leads' => 3, 'max_active_leads' => 10, 'assigned_today' => 1, 'daily_limit' => 5],
        ['lms_employee_id' => 'E2', 'name' => 'Meera Shah', 'active_leads' => 10, 'max_active_leads' => 10],
        ['lms_employee_id' => 'E4', 'name' => 'Asha Rao'],
        ['name' => 'No employee ID'],
    ]);
    $listed(now()->subHour()->toImmutable(), [
        ['lms_employee_id' => 'E1', 'name' => 'Ravi', 'active_leads' => 5, 'max_active_leads' => 10, 'available' => false],
        ['lms_employee_id' => 'E2', 'name' => 'Meera', 'active_leads' => 4],
        ['lms_employee_id' => 'E4', 'name' => 'Asha', 'max_active_leads' => 0],
    ]);
    $listed(now()->subDays(10)->toImmutable(), [['lms_employee_id' => 'E1', 'active_leads' => 7, 'max_active_leads' => 10, 'assigned_today' => 5, 'daily_limit' => 5]]);
    $listed(now()->subDays(40)->toImmutable(), [['lms_employee_id' => 'E1', 'active_leads' => 0, 'max_active_leads' => 10], ['lms_employee_id' => 'E3']]);
    routingDecision(DistributionStrategy::LmsDirect, DecisionOutcome::LeftToLms);

    $capacity = app(DistributionReport::class)->capacity(ReportFilters::fromArray([]));

    expect($capacity)->toMatchArray(['decisions' => 3, 'capped' => false])
        ->and($capacity['rows']->map(fn (array $row): array => [...$row, 'reported_at' => $row['reported_at']->toIso8601String()])->all())->toBe([
            ['employee' => 'Ravi Kumar', 'listed' => 3, 'without_room' => 2, 'without_room_rate' => 66.7, 'average_use' => 50.0, 'active_leads' => 3, 'max_active_leads' => 10, 'assigned_today' => 1, 'daily_limit' => 5, 'reported_at' => '2026-12-15T17:30:00+05:30'],
            ['employee' => 'Asha Rao', 'listed' => 2, 'without_room' => 1, 'without_room_rate' => 50.0, 'average_use' => null, 'active_leads' => 0, 'max_active_leads' => null, 'assigned_today' => 0, 'daily_limit' => null, 'reported_at' => '2026-12-15T17:30:00+05:30'],
            ['employee' => 'Meera Shah', 'listed' => 2, 'without_room' => 1, 'without_room_rate' => 50.0, 'average_use' => 100.0, 'active_leads' => 10, 'max_active_leads' => 10, 'assigned_today' => 0, 'daily_limit' => null, 'reported_at' => '2026-12-15T17:30:00+05:30'],
        ]);
});

it('shows how far the leads each employee holds in the LMS got', function () {
    LmsEmployee::query()->create(['lms_employee_id' => 'E1', 'name' => 'Ravi Kumar']);
    heldLead('E1', LmsMilestone::Disbursed, state: ['disbursed_amount' => 500000]);
    heldLead('E1', LmsMilestone::Qualified, state: ['disbursed_amount' => 900000]);
    heldLead('E1', LmsMilestone::Contacted, LmsOutcome::NotInterested);
    heldLead('E1', LmsMilestone::Approved);
    heldLead('E1', LmsMilestone::Contacted, LmsOutcome::Dropped);
    heldLead('E0', LmsMilestone::Application, LmsOutcome::NotEligible);
    heldLead(null, LmsMilestone::Disbursed);
    heldLead('E1', LmsMilestone::Disbursed, receivedAt: now()->subDays(40));

    expect(app(DistributionReport::class)->salesOutcomes(ReportFilters::fromArray([]))->all())->toBe([
        ['employee' => 'Ravi Kumar', 'leads' => 5, 'qualified' => 3, 'approved' => 2, 'disbursed' => 1, 'disbursed_amount' => 500000.0, 'lost' => 1, 'disbursal_rate' => 20.0],
        ['employee' => 'Held by E0', 'leads' => 1, 'qualified' => 1, 'approved' => 0, 'disbursed' => 0, 'disbursed_amount' => 0.0, 'lost' => 1, 'disbursal_rate' => 0.0],
    ]);
});

it('shows how pools fared: claims, expiries and the median time to claim', function () {
    poolEntry(PoolEntryStatus::Claimed, 4, 'E1');
    poolEntry(PoolEntryStatus::Claimed, 10, 'E1');
    poolEntry(PoolEntryStatus::Claimed, 30, 'E2');
    poolEntry(PoolEntryStatus::Expired);
    poolEntry(PoolEntryStatus::Open);
    poolEntry(PoolEntryStatus::Claimed, 1, 'E1', ['opened_at' => now()->subDays(40)]);

    expect(app(DistributionReport::class)->pools(ReportFilters::fromArray([])))->toBe([
        'opened' => 5, 'claimed' => 3, 'expired' => 1, 'withdrawn' => 0, 'open' => 1, 'claim_rate' => 75.0, 'median_minutes_to_claim' => 10.0,
    ]);
});

it('shows a member limited to some clients only their leads\' routing', function () {
    $theirs = Workspace::factory()->create();
    $list = ['candidates' => [['lms_employee_id' => 'E1']]];
    routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Confirmed, 'E1', ['resolved_at' => now()->addMinutes(50), ...$list]);
    routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Confirmed, 'E1', ['lead_id' => Lead::factory()->create(['workspace_id' => $theirs->id])->id, 'resolved_at' => now()->addMinutes(6), ...$list]);
    poolEntry(PoolEntryStatus::Expired);
    heldLead('E1');
    LeadLmsState::query()->create(['lead_id' => Lead::factory()->create(['workspace_id' => $theirs->id])->id, 'assignee_lms_id' => 'E1']);
    TenantContext::restrictToWorkspaces([$theirs->id]);
    $report = app(DistributionReport::class);
    $filters = ReportFilters::fromArray([]);

    expect($report->byStrategy($filters)->sole()['total'])->toBe(1)
        ->and($report->byEmployee($filters)->sole())->toMatchArray(['requested' => 1, 'median_minutes_to_confirm' => 6.0])
        ->and($report->capacity($filters)['rows']->sole()['listed'])->toBe(1)
        ->and($report->salesOutcomes($filters)->sole()['leads'])->toBe(1)
        ->and($report->pools($filters)['opened'])->toBe(0);
});

it('keeps employees of two LMSs with the same id apart', function () {
    $client = Workspace::factory()->create();
    LmsEmployee::query()->create(['lms_employee_id' => '7', 'name' => 'Ravi Kumar']);
    LmsEmployee::query()->create(['lms_scope' => $client->id, 'lms_employee_id' => '7', 'name' => 'Priya Sharma']);

    foreach ([[0, 10, 1], [0, 10, 1], [$client->id, 30, 0]] as [$scope, $minutes, $active]) {
        $lead = heldLead('7', LmsMilestone::Qualified);
        $lead->update(['lms_scope' => $scope]);
        routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Confirmed, '7', ['lead_id' => $lead->id, 'resolved_at' => now()->addMinutes($minutes), 'candidates' => [['lms_employee_id' => '7', 'name' => 'Seven', 'active_leads' => $active]]]);
        poolEntry(PoolEntryStatus::Claimed, 5, '7', ['lead_id' => $lead->id]);
    }

    $report = app(DistributionReport::class);
    $filters = ReportFilters::fromArray([]);
    $pick = fn (Collection $rows, string ...$keys): array => $rows->map(fn (array $row): array => array_values(Arr::only($row, $keys)))->all();

    expect($pick($report->byEmployee($filters), 'employee', 'requested', 'median_minutes_to_confirm', 'claims'))->toBe([['Ravi Kumar', 2, 10.0, 2], ['Priya Sharma', 1, 30.0, 1]])
        ->and($pick($report->capacity($filters)['rows'], 'employee', 'listed', 'active_leads'))->toBe([['Ravi Kumar', 2, 1], ['Priya Sharma', 1, 0]])
        ->and($pick($report->salesOutcomes($filters), 'employee', 'leads', 'qualified'))->toBe([['Ravi Kumar', 2, 2], ['Priya Sharma', 1, 1]]);
});

it('names an employee the directory does not know by their id, without the LMS it belongs to', function () {
    poolEntry(PoolEntryStatus::Claimed, 5, 'E9');

    expect(app(DistributionReport::class)->byEmployee(ReportFilters::fromArray([]))->sole()['employee'])->toBe('E9');
});
