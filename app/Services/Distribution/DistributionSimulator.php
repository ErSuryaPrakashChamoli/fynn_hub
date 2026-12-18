<?php

namespace App\Services\Distribution;

use App\Enums\DistributionStrategy;
use App\Models\DistributionPolicyVersion;
use App\Models\Lead;
use App\Services\Distribution\Strategies\FcfsStrategy;
use App\Services\Distribution\Strategies\WeightedStrategy;

/**
 * Previews a policy version on a sample lead without asking the LMS to
 * assign anything: who is eligible now, each employee's chance and, for the
 * weighted draw, the shares a repeatable series of draws gives (the
 * employees' capacity is held as it is now, so the shares converge on the
 * chances). A policy limited to teams shows only the employees of those
 * teams.
 */
class DistributionSimulator
{
    public function __construct(
        private CandidateDirectory $directory,
        private WeightedStrategy $weighted,
        private FcfsStrategy $fcfs,
    ) {}

    /**
     * @return array{strategy: DistributionStrategy, problem: ?string, note: ?string, draws: int, seed: int, teams: list<string>, outside_teams: int, rows: list<array{lms_employee_id: string, name: string, has_capacity: bool, score: ?float, adjusted_score: ?float, probability: ?float, simulated_share: ?float, is_next: bool}>}
     */
    public function simulate(DistributionPolicyVersion $version, Lead $lead, int $draws = 1000, int $seed = 1): array
    {
        $result = ['strategy' => $version->strategy, 'problem' => null, 'note' => null, 'draws' => $draws, 'seed' => $seed, 'teams' => [], 'outside_teams' => 0, 'rows' => []];

        if (! $version->strategy->choosesEmployee()) {
            $result['note'] = $version->strategy->isPool()
                ? 'Pools give no employee a set chance: the first eligible employee to claim the lead gets it.'
                : 'The LMS assigns the lead by its own rules.';

            return $result;
        }

        $context = new RoutingContext($lead, $version);
        $lookup = $this->directory->for($lead, $context->teams());

        if ($lookup->problem !== null) {
            $result['problem'] = $lookup->problem.' Leads would go to the fallback.';

            return $result;
        }

        $result = [...$result, 'teams' => $lookup->teams, 'outside_teams' => $lookup->outsideTeams];

        return $version->strategy === DistributionStrategy::Weighted
            ? [...$result, 'rows' => $this->weightedRows($lookup->candidates, $context, $draws, $seed)]
            : [...$result, 'rows' => $this->fcfsRows($lookup->candidates, $context)];
    }

    /**
     * @param  list<AssignmentCandidate>  $candidates
     * @return list<array{lms_employee_id: string, name: string, has_capacity: bool, score: ?float, adjusted_score: ?float, probability: ?float, simulated_share: ?float, is_next: bool}>
     */
    private function weightedRows(array $candidates, RoutingContext $context, int $draws, int $seed): array
    {
        $ranking = $this->weighted->rank($candidates, $context);
        $random = new SeededRandomSource($seed);
        $wins = [];

        for ($draw = 0; $draw < $draws && $ranking['eligible'] !== []; $draw++) {
            $chosen = WeightedStrategy::draw($ranking['eligible'], $ranking['scores'], $random->fraction() * 100);

            if ($chosen !== null) {
                $wins[$chosen->lmsEmployeeId] = ($wins[$chosen->lmsEmployeeId] ?? 0) + 1;
            }
        }

        return array_map(function (AssignmentCandidate $candidate) use ($ranking, $wins, $draws): array {
            $score = $ranking['scores'][$candidate->lmsEmployeeId] ?? null;

            return [
                'lms_employee_id' => $candidate->lmsEmployeeId,
                'name' => $candidate->name,
                'has_capacity' => $score !== null,
                'score' => $score === null ? null : round($score['score'], 2),
                'adjusted_score' => $score === null ? null : round($score['adjusted'], 2),
                'probability' => $score === null ? null : round($score['probability'], 2),
                'simulated_share' => $score === null || $draws === 0 ? null : round(($wins[$candidate->lmsEmployeeId] ?? 0) / $draws * 100, 2),
                'is_next' => false,
            ];
        }, $candidates);
    }

    /**
     * @param  list<AssignmentCandidate>  $candidates
     * @return list<array{lms_employee_id: string, name: string, has_capacity: bool, score: ?float, adjusted_score: ?float, probability: ?float, simulated_share: ?float, is_next: bool}>
     */
    private function fcfsRows(array $candidates, RoutingContext $context): array
    {
        $next = $this->fcfs->choose($candidates, $context);

        return array_map(fn (AssignmentCandidate $candidate): array => [
            'lms_employee_id' => $candidate->lmsEmployeeId,
            'name' => $candidate->name,
            'has_capacity' => $candidate->hasCapacity(),
            'score' => null,
            'adjusted_score' => null,
            'probability' => null,
            'simulated_share' => null,
            'is_next' => $next?->lmsEmployeeId === $candidate->lmsEmployeeId,
        ], $candidates);
    }
}
