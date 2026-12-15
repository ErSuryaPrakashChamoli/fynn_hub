<?php

use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Enums\PoolEntryStatus;
use App\Models\DistributionDecision;
use App\Models\Lead;
use App\Models\LeadPoolEntry;
use App\Models\LmsEmployee;
use App\Models\Workspace;
use App\Services\Reports\DistributionReport;
use App\Services\Reports\ReportFilters;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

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
            ['employee' => 'Ravi Kumar', 'requested' => 4, 'confirmed' => 2, 'refused' => 1, 'reassigned' => 1, 'waiting' => 0, 'confirmation_rate' => 50.0, 'claims' => 0],
            ['employee' => 'Requested E2', 'requested' => 2, 'confirmed' => 0, 'refused' => 0, 'reassigned' => 0, 'waiting' => 2, 'confirmation_rate' => null, 'claims' => 1],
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
    routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Confirmed, 'E1');
    routingDecision(DistributionStrategy::Fcfs, DecisionOutcome::Confirmed, 'E1', ['lead_id' => Lead::factory()->create(['workspace_id' => $theirs->id])->id]);
    poolEntry(PoolEntryStatus::Expired);
    TenantContext::restrictToWorkspaces([$theirs->id]);
    $report = app(DistributionReport::class);
    $filters = ReportFilters::fromArray([]);

    expect($report->byStrategy($filters)->sole()['total'])->toBe(1)
        ->and($report->byEmployee($filters)->sole()['requested'])->toBe(1)
        ->and($report->pools($filters)['opened'])->toBe(0);
});
