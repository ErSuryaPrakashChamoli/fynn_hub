<?php

use App\Enums\DistributionStrategy;
use App\Models\AuditLog;
use App\Models\DistributionPolicy;
use App\Models\LeadSource;
use App\Models\MarketingCampaign;
use App\Models\Organization;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Distribution\PolicyManager;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

/**
 * @param  array<string, mixed>  $data
 */
function savePolicy(array $data, ?DistributionPolicy $policy = null): DistributionPolicy
{
    return app(PolicyManager::class)->save($policy, ['name' => 'Routing', 'is_active' => true, ...$data], User::factory()->admin()->create());
}

/**
 * @param  array<string, mixed>  $data
 * @return array<string, list<string>>
 */
function policyErrors(array $data): array
{
    try {
        savePolicy($data);
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}

it('saves a weighted policy whose weights add up to exactly 100 as version 1', function () {
    $policy = savePolicy([
        'strategy' => 'weighted',
        'settings' => ['weights' => ['conversion_rate' => 50, 'approval_rate' => 30, 'capacity_headroom' => 20, 'lms_rating' => '']],
    ]);

    expect($policy->current_version)->toBe(1)
        ->and($policy->currentVersion)
        ->strategy->toBe(DistributionStrategy::Weighted)
        ->and($policy->currentVersion->setting('weights'))->toBe(['conversion_rate' => 50, 'approval_rate' => 30, 'capacity_headroom' => 20])
        ->and($policy->currentVersion->setting('minimum_score'))->toEqual(10);
});

it('refuses weights that do not add up to exactly 100', function (array $weights, string $message) {
    expect(policyErrors(['strategy' => 'weighted', 'settings' => ['weights' => $weights]]))
        ->toBe(['settings.weights' => [$message]])
        ->and(DistributionPolicy::query()->count())->toBe(0);
})->with([
    'sum of 99' => [['conversion_rate' => 50, 'approval_rate' => 49], 'The weights must add up to exactly 100%.'],
    'sum of 101' => [['conversion_rate' => 50, 'approval_rate' => 51], 'The weights must add up to exactly 100%.'],
    'an unknown factor' => [['conversion_rate' => 50, 'shoe_size' => 50], 'Unknown factor: shoe_size.'],
]);

it('refuses a fallback that cannot follow the main strategy', function (string $strategy, string $fallback, string $message) {
    expect(policyErrors(['strategy' => $strategy, 'fallback_strategy' => $fallback]))->toBe(['fallback_strategy' => [$message]]);
})->with([
    'the same strategy' => ['fcfs', 'fcfs', 'Choose a fallback different from the main strategy.'],
    'the odd-hour pool' => ['fcfs', 'odd_hour_pool', 'This strategy cannot be a fallback.'],
]);

it('keeps the fallback strategy\'s settings with the main strategy\'s', function () {
    $policy = savePolicy([
        'strategy' => 'open_pool',
        'fallback_strategy' => 'weighted',
        'settings' => ['claim_window_minutes' => 30, 'weights' => ['lms_rating' => 100]],
    ]);

    expect($policy->currentVersion->setting('claim_window_minutes'))->toBe(30)
        ->and($policy->currentVersion->setting('weights'))->toBe(['lms_rating' => 100]);
});

it('versions a policy only when its routing rules change', function () {
    $policy = savePolicy(['strategy' => 'fcfs']);

    savePolicy(['name' => 'Renamed', 'strategy' => 'fcfs', 'priority' => 5], $policy);

    expect($policy->fresh()->current_version)->toBe(1);

    savePolicy(['name' => 'Renamed', 'strategy' => 'open_pool', 'settings' => ['claim_window_minutes' => 10]], $policy);

    expect($policy->fresh()->current_version)->toBe(2)
        ->and($policy->versions()->orderBy('version')->pluck('strategy')->all())->toBe([DistributionStrategy::Fcfs, DistributionStrategy::OpenPool])
        ->and(AuditLog::query()->where('action', 'distribution_policy.versioned')->count())->toBe(2);
});

it('refuses conditions that name another organization\'s source', function () {
    $other = Organization::factory()->create();
    $foreignSource = TenantContext::run($other, fn (): LeadSource => LeadSource::factory()->create());

    expect(policyErrors(['strategy' => 'fcfs', 'conditions' => ['source_codes' => [$foreignSource->code]]]))
        ->toBe(['conditions.source_codes' => ['Choose sources of this organization.']]);
});

it('refuses a schedule with only one end of its time window', function () {
    expect(policyErrors(['strategy' => 'odd_hour_pool', 'conditions' => ['schedule' => ['from' => '20:00']]]))
        ->toBe(['conditions.schedule.from' => ['Give both times of the window as HH:MM, or neither.']]);
});

it('keeps only the working-hours rule of a schedule that follows them', function () {
    $this->organization->update(['settings' => ['working_hours' => ['days' => [1, 2], 'from' => '10:00', 'to' => '19:00']]]);

    $policy = savePolicy(['strategy' => 'odd_hour_pool', 'conditions' => ['schedule' => ['hours' => 'outside', 'days' => [3], 'from' => '20:00', 'to' => '09:30', 'holidays' => 'exclude']]]);

    expect($policy->conditions)->toBe(['schedule' => ['hours' => 'outside']])
        ->and($policy->currentVersion->setting('release_at'))->toBe('10:00');
});

it('refuses a working-hours rule it cannot follow', function (?array $workingHours, string $rule, string $message) {
    $this->organization->update(['settings' => ['working_hours' => $workingHours]]);

    expect(policyErrors(['strategy' => 'fcfs', 'conditions' => ['schedule' => ['hours' => $rule]]]))->toBe(['conditions.schedule.hours' => [$message]]);
})->with([
    'no working hours set' => [null, 'during', 'Set the working hours in Organization settings first.'],
    'an unknown rule' => [['days' => [1], 'from' => '10:00', 'to' => '19:00'], 'sometimes', 'Choose during or outside working hours.'],
]);

it('restores an earlier version as a new version', function () {
    $policy = savePolicy(['strategy' => 'fcfs', 'settings' => ['max_attempts' => 2]]);
    savePolicy(['strategy' => 'open_pool'], $policy);

    app(PolicyManager::class)->restore($policy->fresh(), $policy->versions()->where('version', 1)->sole(), User::factory()->admin()->create());

    expect($policy->fresh())
        ->current_version->toBe(3)
        ->strategy->toBe(DistributionStrategy::Fcfs)
        ->and($policy->fresh()->currentVersion->setting('max_attempts'))->toBe(2)
        ->and($policy->versions()->count())->toBe(3);
});

it('refuses the manual strategy for a policy', function () {
    expect(policyErrors(['strategy' => 'manual']))->toBe(['strategy' => ['Choose a strategy.']]);
});

it('keeps each chosen campaign once', function () {
    $campaign = MarketingCampaign::factory()->create();

    $policy = savePolicy(['strategy' => 'fcfs', 'conditions' => ['workspace_ids' => [$campaign->workspace_id], 'marketing_campaign_ids' => [$campaign->id, (string) $campaign->id]]]);

    expect($policy->currentVersion->conditions)->toBe(['workspace_ids' => [$campaign->workspace_id], 'marketing_campaign_ids' => [$campaign->id]]);
});

it('refuses campaign conditions no lead could meet', function (Closure $conditions, string $message) {
    expect(policyErrors(['strategy' => 'fcfs', 'conditions' => $conditions()]))
        ->toBe(['conditions.marketing_campaign_ids' => [$message]])
        ->and(DistributionPolicy::query()->count())->toBe(0);
})->with([
    'another organization\'s campaign' => [
        fn (): array => ['marketing_campaign_ids' => [TenantContext::run(Organization::factory()->create(), fn (): MarketingCampaign => MarketingCampaign::factory()->create())->id]],
        'Choose campaigns of this organization.',
    ],
    'a campaign of a client the policy leaves out' => [
        fn (): array => ['workspace_ids' => [Workspace::factory()->create()->id], 'marketing_campaign_ids' => [MarketingCampaign::factory()->create()->id]],
        'None of these campaigns is for one of the chosen workspaces, so the policy would match no lead.',
    ],
]);

it('keeps the teams of strategies that choose an employee, each once whatever its case', function (string $strategy, string $fallback, ?array $teams) {
    $policy = savePolicy([
        'strategy' => $strategy,
        'fallback_strategy' => $fallback,
        'settings' => ['weights' => ['lms_rating' => 100], 'teams' => ['  North   2 ', 'north 2', 'South', '', null, ['East']]],
    ]);

    expect($policy->currentVersion->setting('teams'))->toBe($teams);
})->with([
    'first come first served' => ['fcfs', 'lms_direct', ['North 2', 'South']],
    'the weighted draw as the fallback' => ['open_pool', 'weighted', ['North 2', 'South']],
    'a pool' => ['open_pool', 'lms_direct', null],
    'the LMS\'s own rules' => ['lms_direct', 'lms_direct', null],
]);

it('keeps the version of a policy saved before teams existed when its rules stay the same', function () {
    $policy = DistributionPolicy::factory()->fcfs()->create();

    savePolicy(['name' => $policy->name, 'strategy' => 'fcfs'], $policy);

    expect($policy->fresh()->current_version)->toBe(1);
});

it('keeps up to 50 teams of up to 100 characters', function () {
    $teams = array_map(fn (int $number): string => str_pad("Team {$number} ", 100, 'x'), range(1, 50));

    expect(savePolicy(['strategy' => 'fcfs', 'settings' => ['teams' => $teams]])->currentVersion->setting('teams'))->toBe($teams);
});

it('refuses team lists it cannot keep', function (array $teams, string $message) {
    expect(policyErrors(['strategy' => 'fcfs', 'settings' => ['teams' => $teams]]))->toBe(['settings.teams' => [$message]]);
})->with([
    'a name over 100 characters' => [[str_repeat('n', 101)], 'Team names have at most 100 characters.'],
    'more than 50 teams' => [array_map(fn (int $number): string => "Team {$number}", range(1, 51)), 'Name at most 50 teams.'],
]);
