<?php

use App\Services\Distribution\AssignmentCandidate;
use Carbon\CarbonImmutable;

it('has capacity only when available and under both limits', function (array $attributes, bool $hasCapacity) {
    $candidate = new AssignmentCandidate(...['lmsEmployeeId' => 'E-1', 'name' => 'Ana', ...$attributes]);

    expect($candidate->hasCapacity())->toBe($hasCapacity);
})->with([
    'no limits' => [[], true],
    'under both limits' => [['activeLeads' => 4, 'maxActiveLeads' => 5, 'assignedToday' => 9, 'dailyLimit' => 10], true],
    'unavailable' => [['isAvailable' => false], false],
    'at the active-lead limit' => [['activeLeads' => 5, 'maxActiveLeads' => 5], false],
    'at the daily limit' => [['assignedToday' => 10, 'dailyLimit' => 10], false],
]);

it('frees workload in proportion to the active-lead limit', function (int $active, ?int $max, float $factor) {
    expect((new AssignmentCandidate('E-1', 'Ana', activeLeads: $active, maxActiveLeads: $max))->workloadFactor())->toBe($factor);
})->with([
    'no limit' => [7, null, 1.0],
    'a quarter used' => [5, 20, 0.75],
    'full' => [20, 20, 0.0],
    'over the limit' => [25, 20, 0.0],
    'a limit of zero' => [0, 0, 0.0],
]);

it('ramps new joiners up linearly, never below the floor', function (?string $joinedOn, float $factor) {
    $candidate = new AssignmentCandidate('E-1', 'Ana', joinedOn: $joinedOn === null ? null : CarbonImmutable::parse($joinedOn));

    expect($candidate->rampUpFactor(30, 0.25, CarbonImmutable::parse('2026-12-31')))->toBe($factor);
})->with([
    'unknown joining date' => [null, 1.0],
    'joined today' => ['2026-12-31', 0.25],
    'half-way' => ['2026-12-16', 0.5],
    'ramped up' => ['2026-10-01', 1.0],
]);

it('reads the LMS candidate format and ignores an entry without an employee ID', function () {
    $candidate = AssignmentCandidate::fromArray(['lms_employee_id' => 104, 'name' => 'Priya', 'available' => false, 'active_leads' => 3, 'max_active_leads' => 10, 'rating' => 140]);

    expect($candidate)
        ->lmsEmployeeId->toBe('104')
        ->isAvailable->toBeFalse()
        ->activeLeads->toBe(3)
        ->maxActiveLeads->toBe(10)
        ->rating->toBe(100.0)
        ->and(AssignmentCandidate::fromArray(['name' => 'Nobody']))->toBeNull();
});

it('reads the team the LMS lists an employee in', function (mixed $team, ?string $read) {
    expect(AssignmentCandidate::fromArray(['lms_employee_id' => 'E-1', 'team' => $team])?->team)->toBe($read);
})->with([
    'a name' => [' North 2 ', 'North 2'],
    'blank' => ['  ', null],
    'not text' => [12, null],
    'a name over 100 characters' => [str_repeat('n', 120), str_repeat('n', 100)],
]);

it('belongs to a team named in any case', function (?string $team, array $teams, bool $inTeam) {
    expect((new AssignmentCandidate('E-1', 'Ana', team: $team))->inTeam($teams))->toBe($inTeam);
})->with([
    'the same name in another case' => ['North 2', ['South', 'NORTH 2'], true],
    'another team' => ['North 2', ['South'], false],
    'no team from the LMS' => [null, ['North 2'], false],
]);
