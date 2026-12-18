<?php

use App\Services\Distribution\CandidateLookup;

it('says why nobody can take the lead, naming the policy\'s teams and who they leave out', function (array $teams, int $outside, string $reason) {
    expect((new CandidateLookup(teams: $teams, outsideTeams: $outside))->nobodyFree())->toBe($reason);
})->with([
    'no teams' => [[], 0, 'No eligible employee has free capacity.'],
    'teams that leave nobody out' => [['North', 'South'], 0, 'No eligible employee of the teams North, South has free capacity.'],
    'teams that leave one out' => [['North'], 1, 'No eligible employee of the teams North has free capacity. 1 other eligible employee is not in these teams.'],
    'teams that leave several out' => [['North'], 4, 'No eligible employee of the teams North has free capacity. 4 other eligible employees are not in these teams.'],
]);
