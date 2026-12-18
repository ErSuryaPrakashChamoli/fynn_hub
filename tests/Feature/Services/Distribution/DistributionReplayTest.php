<?php

use App\Enums\DecisionOutcome;
use App\Enums\DistributionStrategy;
use App\Models\DistributionDecision;
use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LeadLmsState;
use App\Models\LeadPoolEntry;
use App\Models\LeadSource;
use App\Models\LeadStatusChange;
use App\Models\OutboundDelivery;
use App\Models\Workspace;
use App\Services\Distribution\DistributionReplay;
use App\Services\Distribution\Factors\PerformanceHistory;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'UTC'));
});

/**
 * An employee as the LMS listed them at a decision: free, unless the
 * overrides say otherwise.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function listedEmployee(string $id, array $overrides = []): array
{
    return [
        'lms_employee_id' => $id,
        'name' => replayEmployeeName($id),
        'available' => true,
        'active_leads' => 0,
        'max_active_leads' => 10,
        ...$overrides,
    ];
}

function replayEmployeeName(string $id): string
{
    return ['E-1' => 'Ana', 'E-2' => 'Ben', 'E-3' => 'Chitra'][$id] ?? $id;
}

/**
 * A lead received at a moment in the organization's time zone, first
 * routed by the policy (or by the LMS's own rules when none), with the
 * LMS's list kept when given, and assigned to the employee when given.
 *
 * @param  list<array<string, mixed>>|null  $candidates
 * @param  array<string, mixed>  $attributes
 */
function pastRoutedLead(string $receivedAt, ?DistributionPolicy $policy = null, ?array $candidates = null, ?string $assignee = null, array $attributes = []): Lead
{
    $lead = Lead::factory()->create(['received_at' => CarbonImmutable::parse($receivedAt, TenantContext::timezone())->utc(), ...$attributes]);

    DistributionDecision::query()->create([
        'lead_id' => $lead->getKey(),
        'distribution_policy_id' => $policy?->getKey(),
        'distribution_policy_version_id' => $policy?->currentVersion?->getKey(),
        'strategy' => $policy?->strategy ?? DistributionStrategy::LmsDirect,
        'outcome' => $assignee === null ? DecisionOutcome::LeftToLms : DecisionOutcome::Confirmed,
        'requested_lms_employee_id' => $candidates === null ? null : $assignee,
        'candidates' => $candidates,
        'confirmed_lms_employee_id' => $assignee,
        'decided_at' => $lead->received_at,
    ]);

    if ($assignee !== null) {
        $lead->lmsState()->create(['assignee_lms_id' => $assignee, 'assignee_name' => replayEmployeeName($assignee)]);
    }

    return $lead;
}

/**
 * The replay of the policy's saved version over 1–7 December 2026.
 *
 * @return array<string, mixed>
 */
function replayOf(DistributionPolicy $policy, int $seed = 1, string $from = '2026-12-01', string $until = '2026-12-07'): array
{
    return app(DistributionReplay::class)->replay($policy->currentVersion()->first(), CarbonImmutable::parse($from), CarbonImmutable::parse($until), $seed);
}

function sourceCoded(string $code): LeadSource
{
    return LeadSource::factory()->create(['code' => $code]);
}

it('chooses first come first served from the list the LMS kept and compares it with who got each lead', function () {
    $before = DistributionPolicy::factory()->fcfs()->create(['name' => 'Old rota', 'priority' => 100]);
    $policy = DistributionPolicy::factory()->fcfs()->create(['name' => 'New rota', 'priority' => 10]);
    pastRoutedLead('2026-12-01 10:00', $before, [
        listedEmployee('E-1', ['last_assigned_at' => '2026-12-01T09:00:00+05:30']),
        listedEmployee('E-2', ['last_assigned_at' => '2026-12-01T08:00:00+05:30']),
    ], 'E-2');
    $changed = pastRoutedLead('2026-12-02 10:00', $before, [
        listedEmployee('E-1', ['active_leads' => 10]),
        listedEmployee('E-2'),
    ], 'E-1');
    pastRoutedLead('2026-12-01 08:00', assignee: 'E-3');

    $replay = replayOf($policy);

    expect($replay)
        ->toMatchArray(['leads' => 3, 'capped' => false, 'taken' => 3, 'released' => 0, 'strategy' => 'First come, first served'])
        ->and($replay['results'])->toBe(['same' => 1, 'different' => 1, 'nobody_free' => 0, 'pool' => 0, 'lms' => 0, 'no_list' => 1])
        ->and($replay['taken_from'])->toBe([['label' => 'Old rota', 'leads' => 2], ['label' => 'No policy: the LMS\'s own rules', 'leads' => 1]])
        ->and($replay['employees'])->toBe([
            ['lms_employee_id' => 'E-2', 'name' => 'Ben', 'actual' => 1, 'replay' => 2],
            ['lms_employee_id' => 'E-1', 'name' => 'Ana', 'actual' => 1, 'replay' => 0],
            ['lms_employee_id' => 'E-3', 'name' => 'Chitra', 'actual' => 1, 'replay' => 0],
        ])
        ->and($replay['changes'])->toBe([
            ['reference' => $changed->reference, 'received_at' => '2 Dec 2026, 10:00', 'actual' => 'Old rota → Ana', 'replay' => 'Ben'],
        ]);
});

it('saves nothing and asks the LMS nothing', function () {
    Http::preventStrayRequests();
    $policy = DistributionPolicy::factory()->weighted(['capacity_headroom' => 100])->create();
    pastRoutedLead('2026-12-01 10:00', $policy, [listedEmployee('E-1'), listedEmployee('E-2')], 'E-1');
    $counts = fn (): array => [DistributionDecision::query()->count(), LeadLmsState::query()->count(), LeadPoolEntry::query()->count(), OutboundDelivery::query()->count(), LeadStatusChange::query()->count()];
    $before = $counts();

    replayOf($policy);

    expect($counts())->toBe($before);
});

it('replays the leads received on the chosen days in the organization\'s time zone, and only routed ones', function () {
    $policy = DistributionPolicy::factory()->create();
    pastRoutedLead('2026-11-30 23:59', assignee: 'E-1');
    pastRoutedLead('2026-12-01 00:30', assignee: 'E-1');
    pastRoutedLead('2026-12-07 23:59', assignee: 'E-1');
    pastRoutedLead('2026-12-08 00:00', assignee: 'E-1');
    Lead::factory()->create(['received_at' => CarbonImmutable::parse('2026-12-03 10:00', TenantContext::timezone())->utc()]);

    expect(replayOf($policy))->toMatchArray(['leads' => 2, 'taken' => 2]);
});

it('leaves a lead to an active policy that comes before it', function () {
    $equalAndOlder = DistributionPolicy::factory()->withConditions(['source_codes' => ['partner-a']])->create(['priority' => 10]);
    $policy = DistributionPolicy::factory()->fcfs()->create(['priority' => 10]);
    DistributionPolicy::factory()->create(['priority' => 10]);
    DistributionPolicy::factory()->inactive()->create(['priority' => 1]);
    DistributionPolicy::factory()->withConditions(['source_codes' => ['partner-b']])->create(['priority' => 5]);

    foreach (['partner-a', 'partner-b', 'partner-c'] as $code) {
        pastRoutedLead('2026-12-02 10:00', $equalAndOlder, [listedEmployee('E-1')], 'E-1', ['lead_source_id' => sourceCoded($code)->getKey()]);
    }

    expect(replayOf($policy))->toMatchArray(['leads' => 3, 'taken' => 1]);
});

it('counts and lists the leads this policy routed that its saved version now leaves to others', function () {
    $policy = DistributionPolicy::factory()->fcfs()->withConditions(['source_codes' => ['partner-a']])->create(['name' => 'Partner A', 'priority' => 10]);
    DistributionPolicy::factory()->withConditions(['source_codes' => ['partner-b']])->create(['name' => 'Partner B', 'priority' => 20]);
    pastRoutedLead('2026-12-02 10:00', $policy, [listedEmployee('E-1')], 'E-1', ['lead_source_id' => sourceCoded('partner-a')->getKey()]);
    $toRival = pastRoutedLead('2026-12-02 11:00', $policy, [listedEmployee('E-1')], 'E-1', ['lead_source_id' => sourceCoded('partner-b')->getKey()]);
    $toLms = pastRoutedLead('2026-12-02 12:00', $policy, [listedEmployee('E-1')], 'E-1', ['lead_source_id' => sourceCoded('partner-c')->getKey()]);
    pastRoutedLead('2026-12-02 13:00', assignee: 'E-1', attributes: ['lead_source_id' => sourceCoded('partner-d')->getKey()]);

    $replay = replayOf($policy);

    expect($replay)->toMatchArray(['leads' => 4, 'taken' => 1, 'released' => 2])
        ->and($replay['changes'])->toBe([
            ['reference' => $toRival->reference, 'received_at' => '2 Dec 2026, 11:00', 'actual' => 'Partner A → Ana', 'replay' => 'Goes to Partner B'],
            ['reference' => $toLms->reference, 'received_at' => '2 Dec 2026, 12:00', 'actual' => 'Partner A → Ana', 'replay' => 'No policy: the LMS\'s own rules'],
        ]);
});

it('releases a lead that an active policy before it now takes', function () {
    $policy = DistributionPolicy::factory()->fcfs()->create(['name' => 'Everyone', 'priority' => 10]);
    DistributionPolicy::factory()->withConditions(['source_codes' => ['partner-a']])->create(['name' => 'Partner A second', 'priority' => 7]);
    DistributionPolicy::factory()->withConditions(['source_codes' => ['partner-a']])->create(['name' => 'Partner A first', 'priority' => 5]);
    pastRoutedLead('2026-12-02 10:00', $policy, [listedEmployee('E-1')], 'E-1', ['lead_source_id' => sourceCoded('partner-a')->getKey()]);

    $replay = replayOf($policy);

    expect($replay)->toMatchArray(['taken' => 0, 'released' => 1])
        ->and($replay['changes'][0]['replay'])->toBe('Goes to Partner A first');
});

it('chooses only employees of the policy\'s teams, and keeps no list when the LMS named no teams', function () {
    $policy = DistributionPolicy::factory()->fcfs()->teams(['south'])->create();
    pastRoutedLead('2026-12-02 10:00', $policy, [
        listedEmployee('E-1', ['team' => 'North']),
        listedEmployee('E-2', ['team' => 'South', 'last_assigned_at' => '2026-12-02T09:00:00+05:30']),
    ], 'E-1');
    pastRoutedLead('2026-12-03 10:00', $policy, [listedEmployee('E-1'), listedEmployee('E-2')], 'E-1');

    $replay = replayOf($policy);

    expect($replay['results'])->toMatchArray(['different' => 1, 'no_list' => 1])
        ->and($replay['employees'])->toContain(['lms_employee_id' => 'E-2', 'name' => 'Ben', 'actual' => 0, 'replay' => 1]);
});

it('goes to the fallback when nobody in the list is free', function () {
    $policy = DistributionPolicy::factory()->fcfs()->fallback(DistributionStrategy::OpenPool)->create();
    pastRoutedLead('2026-12-02 10:00', $policy, [listedEmployee('E-1', ['available' => false]), listedEmployee('E-2', ['active_leads' => 10])], 'E-1');

    $replay = replayOf($policy);

    expect($replay['results']['nobody_free'])->toBe(1)
        ->and($replay['fallback'])->toBe('Open pool')
        ->and($replay['changes'][0]['replay'])->toBe('Nobody free, so: Open pool');
});

it('lists a lead a pool or the LMS would take only when it was handled otherwise', function (Closure $makePolicy, string $outcome, string $replayed) {
    /** @var DistributionPolicy $policy */
    $policy = $makePolicy();
    $alike = pastRoutedLead('2026-12-02 10:00', $policy, assignee: 'E-1');
    $other = pastRoutedLead('2026-12-02 11:00', DistributionPolicy::factory()->fcfs()->inactive()->create(['name' => 'Rota']), [listedEmployee('E-1')], 'E-1');

    $replay = replayOf($policy);

    expect($replay['results'][$outcome])->toBe(2)
        ->and($replay['changes'])->toBe([
            ['reference' => $other->reference, 'received_at' => '2 Dec 2026, 11:00', 'actual' => 'Rota → Ana', 'replay' => $replayed],
        ])
        ->and($alike->distributionDecisions()->count())->toBe(1);
})->with([
    'open pool' => [fn (): DistributionPolicy => DistributionPolicy::factory()->openPool()->create(), 'pool', 'Published to the pool'],
    'the LMS\'s own rules' => [fn (): DistributionPolicy => DistributionPolicy::factory()->create(), 'lms', 'Left to the LMS'],
]);

it('uses the list of a later decision when the first kept none', function () {
    $policy = DistributionPolicy::factory()->fcfs()->create();
    $lead = pastRoutedLead('2026-12-02 10:00', DistributionPolicy::factory()->openPool()->inactive()->create(), assignee: 'E-2');
    DistributionDecision::query()->create([
        'lead_id' => $lead->getKey(),
        'strategy' => DistributionStrategy::Fcfs,
        'outcome' => DecisionOutcome::Confirmed,
        'attempt' => 2,
        'candidates' => [listedEmployee('E-1', ['available' => false]), listedEmployee('E-2')],
        'confirmed_lms_employee_id' => 'E-2',
        'decided_at' => $lead->received_at,
    ]);

    expect(replayOf($policy)['results'])->toMatchArray(['same' => 1, 'no_list' => 0]);
});

it('draws the same employees for the same seed and others for another', function () {
    $policy = DistributionPolicy::factory()->weighted(['capacity_headroom' => 100])->create();

    foreach (range(10, 17) as $hour) {
        pastRoutedLead("2026-12-01 {$hour}:00", $policy, [listedEmployee('E-1'), listedEmployee('E-2')], 'E-1');
    }

    $drawn = fn (int $seed): array => array_column(replayOf($policy, $seed)['employees'], 'replay', 'lms_employee_id');

    expect($drawn(3))->toBe($drawn(3))
        ->and($drawn(3))->not->toBe($drawn(4))
        ->and(array_sum($drawn(3)))->toBe(8);
});

it('weights performance as it stood before each lead\'s day, and gives the same draws for the same seed', function () {
    $policy = DistributionPolicy::factory()->weighted(['approval_rate' => 100])->create();
    $policy->currentVersion->update(['settings' => [...$policy->currentVersion->settings, 'minimum_score' => 0]]);
    $dayStart = CarbonImmutable::parse('2026-12-01', TenantContext::timezone());

    foreach (['E-1' => $dayStart->subDays(5)->utc(), 'E-2' => $dayStart->addHour()->utc()] as $employee => $approvedAt) {
        foreach (range(1, 5) as $ignored) {
            $state = Lead::factory()->create()->lmsState()->create(['assignee_lms_id' => $employee, 'approved_at' => $approvedAt]);
            $state->forceFill(['created_at' => $dayStart->subDays(10)->utc()])->save();
        }
    }

    foreach (range(10, 17) as $hour) {
        pastRoutedLead("2026-12-01 {$hour}:00", $policy, [listedEmployee('E-1'), listedEmployee('E-2')], 'E-2');
    }

    $replay = replayOf($policy, seed: 7);

    expect($replay['results'])->toMatchArray(['same' => 0, 'different' => 8])
        ->and(collect($replay['employees'])->firstWhere('lms_employee_id', 'E-1')['replay'])->toBe(8)
        ->and(replayOf($policy, seed: 7))->toBe($replay);
});

it('reads performance as it stood at a moment: leads created and outcomes recorded in the look-back before it', function () {
    $at = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, TenantContext::timezone())->utc();

    foreach ([
        ['2026-11-05 10:00', '2026-11-20 10:00', '2026-11-25 10:00'],
        ['2026-11-20 10:00', '2026-12-02 10:00', '2026-12-03 10:00'],
        ['2026-12-02 10:00', '2026-12-03 10:00', null],
        ['2026-10-30 10:00', '2026-11-02 10:00', null],
    ] as [$created, $approved, $disbursed]) {
        Lead::factory()->create()->lmsState()->create(['assignee_lms_id' => 'E-1', 'approved_at' => $at($approved), 'disbursed_at' => $disbursed === null ? null : $at($disbursed)])
            ->forceFill(['created_at' => $at($created)])->save();
    }

    expect(PerformanceHistory::load(30, 1, $at('2026-12-01 00:00'))->byEmployee)->toBe(['E-1' => ['assigned' => 2, 'approved' => 1, 'disbursed' => 1]])
        ->and(PerformanceHistory::load(30, 1)->byEmployee)->toBe(['E-1' => ['assigned' => 2, 'approved' => 2, 'disbursed' => 1]]);
});

it('ramps up a new employee by the lead\'s day, not today', function () {
    $policy = DistributionPolicy::factory()->weighted(['capacity_headroom' => 100])->create();
    $policy->currentVersion->update(['settings' => [...$policy->currentVersion->settings, 'ramp_floor' => 0]]);

    foreach (range(10, 17) as $hour) {
        pastRoutedLead("2026-12-01 {$hour}:00", $policy, [listedEmployee('E-1', ['joined_on' => '2026-12-01']), listedEmployee('E-2', ['joined_on' => '2025-01-01'])], 'E-2');
    }

    expect(replayOf($policy)['results'])->toMatchArray(['same' => 8, 'different' => 0]);
});

it('replays at most the first 2,000 leads of the days and lists at most 50 of them', function () {
    $policy = DistributionPolicy::factory()->openPool()->create();
    $template = pastRoutedLead('2026-12-01 09:00');
    $row = collect($template->getAttributes())->except(['id', 'reference', 'central_lead_id'])->all();
    $decision = collect($template->distributionDecisions()->sole()->getAttributes())->except(['id', 'lead_id'])->all();

    foreach (array_chunk(range(1, DistributionReplay::MaxLeads), 250) as $chunk) {
        $ids = [];

        foreach ($chunk as $number) {
            $ids[] = DB::table('leads')->insertGetId([...$row, 'reference' => 'FH-REPLAY-'.$number, 'central_lead_id' => (string) Str::ulid(), 'received_at' => CarbonImmutable::parse('2026-12-02 10:00', TenantContext::timezone())->utc()]);
        }

        DB::table('distribution_decisions')->insert(array_map(fn (int $id): array => [...$decision, 'lead_id' => $id], $ids));
    }

    $replay = replayOf($policy);

    expect($replay)->toMatchArray(['leads' => DistributionReplay::MaxLeads, 'capped' => true, 'taken' => DistributionReplay::MaxLeads])
        ->and($replay['results']['pool'])->toBe(DistributionReplay::MaxLeads)
        ->and($replay['changes'])->toHaveCount(DistributionReplay::MaxChanges)
        ->and(replayOf($policy, from: '2026-12-02'))->toMatchArray(['leads' => DistributionReplay::MaxLeads, 'capped' => false]);
});

it('keeps employees of two LMSs with the same id apart, each judged by the results in their own LMS', function () {
    $client = Workspace::factory()->create();
    $policy = DistributionPolicy::factory()->weighted(['conversion_rate' => 100])->create();
    $policy->currentVersion->update(['settings' => [...$policy->currentVersion->settings, 'minimum_score' => 0]]);

    // In the organization's LMS E-1 disburses everything, in the client's nothing; E-2 the other way round.
    foreach ([[0, 'E-1'], [$client->id, 'E-2']] as [$scope, $winner]) {
        foreach (range(1, 5) as $ignored) {
            foreach (['E-1', 'E-2'] as $id) {
                Lead::factory()->create(['lms_scope' => $scope])->lmsState()->create(['assignee_lms_id' => $id, 'disbursed_at' => $id === $winner ? '2026-11-21 10:00' : null])
                    ->forceFill(['created_at' => '2026-11-20 10:00'])->save();
            }
        }
    }

    foreach ([0, 0, $client->id] as $index => $scope) {
        pastRoutedLead('2026-12-01 1'.$index.':00', $policy, [listedEmployee('E-1'), listedEmployee('E-2')], 'E-1', ['lms_scope' => $scope]);
    }

    pastRoutedLead('2026-12-01 14:00', $policy, [listedEmployee('E-2')], 'E-2');

    expect(array_map(fn (array $row): array => [$row['lms_employee_id'], $row['actual'], $row['replay']], replayOf($policy)['employees']))
        ->toBe([['E-1', 2, 2], ['E-1', 1, 0], ['E-2', 0, 1], ['E-2', 1, 0]]);
});
