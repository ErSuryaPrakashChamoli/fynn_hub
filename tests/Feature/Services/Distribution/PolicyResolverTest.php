<?php

use App\Models\DistributionPolicy;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Services\Distribution\PolicyResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('applies the matching active policy with the lowest priority number', function () {
    $lead = Lead::factory()->create();
    DistributionPolicy::factory()->fcfs()->create(['priority' => 1, 'is_active' => false]);
    DistributionPolicy::factory()->weighted()->create(['priority' => 20]);
    $chosen = DistributionPolicy::factory()->openPool()->create(['priority' => 10]);
    DistributionPolicy::factory()->fcfs()->withConditions(['source_codes' => ['someone-else']])->create(['priority' => 5]);

    expect(app(PolicyResolver::class)->resolve($lead)?->distribution_policy_id)->toBe($chosen->getKey());
});

it('returns no policy when none matches', function () {
    $lead = Lead::factory()->create();
    DistributionPolicy::factory()->fcfs()->withConditions(['source_codes' => ['someone-else']])->create();

    expect(app(PolicyResolver::class)->resolve($lead))->toBeNull();
});

it('matches a lead by its source, product and workspace', function () {
    $source = LeadSource::factory()->create();
    $lead = Lead::factory()->for($source, 'source')->create();
    $policy = DistributionPolicy::factory()->fcfs()->withConditions([
        'source_codes' => [$source->code],
        'workspace_ids' => [$lead->workspace_id],
    ])->create();

    expect(app(PolicyResolver::class)->resolve($lead)?->distribution_policy_id)->toBe($policy->getKey());
});

it('places a moment in a weekly window in the organization\'s timezone', function (string $localTime, bool $inWindow) {
    $this->organization->update(['timezone' => 'Asia/Kolkata']);

    $schedule = ['days' => [1], 'from' => '20:00', 'to' => '09:30'];
    $at = CarbonImmutable::parse($localTime, 'Asia/Kolkata')->utc();

    expect(app(PolicyResolver::class)->inSchedule($schedule, $at))->toBe($inWindow);
})->with([
    'Monday evening, after the start' => ['2026-12-14 21:15', true],
    'Monday evening, before the start' => ['2026-12-14 19:59', false],
    'Tuesday early morning, the night that began Monday' => ['2026-12-15 03:00', true],
    'Tuesday at the end time' => ['2026-12-15 09:30', false],
    'Monday early morning, the night that began Sunday' => ['2026-12-14 03:00', false],
    'Tuesday evening, a day outside the window' => ['2026-12-15 21:00', false],
]);

it('applies a policy all day or never on the organization\'s holidays, as configured', function (string $rule, bool $inWindow) {
    $this->organization->update(['timezone' => 'Asia/Kolkata', 'settings' => ['holidays' => ['2026-12-25']]]);

    $schedule = ['days' => [1, 2, 3, 4, 5], 'from' => '09:30', 'to' => '20:00', 'holidays' => $rule];
    $christmasNoon = CarbonImmutable::parse('2026-12-25 12:00', 'Asia/Kolkata');

    expect(app(PolicyResolver::class)->inSchedule($schedule, $christmasNoon))->toBe($inWindow);
})->with([
    'applies all day' => ['include', true],
    'does not apply' => ['exclude', false],
]);
