<?php

namespace App\Services\Distribution\Strategies;

use App\Services\Distribution\AssignmentCandidate;
use App\Services\Distribution\CandidateDirectory;
use App\Services\Distribution\Factors\FactorRegistry;
use App\Services\Distribution\Factors\PerformanceHistory;
use App\Services\Distribution\RandomSource;
use App\Services\Distribution\RoutingContext;
use App\Services\Distribution\StrategyResult;
use App\Services\Distribution\WeightedScorer;
use Carbon\CarbonImmutable;

/**
 * Performance-weighted draw. Each eligible employee's chance is P_i from
 * WeightedScorer, using the policy's factor weights, S_min, γ, ramp-up
 * days and floor. Every number is stored with the decision.
 */
class WeightedStrategy implements Strategy
{
    public function __construct(
        private CandidateDirectory $directory,
        private FactorRegistry $factors,
        private WeightedScorer $scorer,
        private RandomSource $random,
    ) {}

    public function decide(RoutingContext $context): StrategyResult
    {
        $lookup = $this->directory->for($context->lead, $context->teams());

        if ($lookup->problem !== null) {
            return StrategyResult::unavailable($lookup->problem);
        }

        $ranking = $this->rank($lookup->candidates, $context);
        $snapshot = $this->snapshot($lookup->candidates, $ranking['snapshot'], $context);

        if ($ranking['eligible'] === []) {
            return StrategyResult::noCandidate($lookup->nobodyFree(), $snapshot);
        }

        $draw = $this->random->fraction() * 100;
        $chosen = self::draw($ranking['eligible'], $ranking['scores'], $draw);

        if ($chosen === null) {
            return StrategyResult::noCandidate('Every eligible employee scored zero (full or not ramped up).', $snapshot);
        }

        return StrategyResult::assign($chosen, $snapshot, $ranking['scores'][$chosen->lmsEmployeeId]['probability'], 'Weighted draw '.round($draw, 2).' of 100.');
    }

    /**
     * Every employee the LMS listed, in its order, as first come first
     * served keeps them: the scored ones with their factors and chance, and
     * whether each had room and was left out, so the decision shows who
     * was full and capacity reports see the whole list.
     *
     * @param  list<AssignmentCandidate>  $candidates
     * @param  list<array<string, mixed>>  $scored
     * @return list<array<string, mixed>>
     */
    private function snapshot(array $candidates, array $scored, RoutingContext $context): array
    {
        $scored = array_column($scored, null, 'lms_employee_id');

        return array_map(fn (AssignmentCandidate $candidate): array => [
            ...($scored[$candidate->lmsEmployeeId] ?? $candidate->toArray()),
            'has_capacity' => $candidate->hasCapacity(),
            'excluded' => in_array($candidate->lmsEmployeeId, $context->excludedEmployeeIds, true),
        ], $candidates);
    }

    /**
     * Scores the employees with free capacity who are not excluded:
     * S_i, A_i and P_i, plus the factor values behind them.
     *
     * A replay passes the performance history and the day of the lead it
     * re-routes; otherwise both are as of now.
     *
     * @param  list<AssignmentCandidate>  $candidates
     * @return array{eligible: list<AssignmentCandidate>, scores: array<string, array{score: float, adjusted: float, probability: float}>, snapshot: list<array<string, mixed>>}
     */
    public function rank(array $candidates, RoutingContext $context, ?PerformanceHistory $history = null, ?CarbonImmutable $today = null): array
    {
        $eligible = array_values(array_filter(
            $candidates,
            fn (AssignmentCandidate $candidate): bool => $candidate->hasCapacity() && ! in_array($candidate->lmsEmployeeId, $context->excludedEmployeeIds, true),
        ));

        if ($eligible === []) {
            return ['eligible' => [], 'scores' => [], 'snapshot' => []];
        }

        /** @var array<string, int> $weights */
        $weights = array_map(intval(...), (array) $context->setting('weights', []));
        $history ??= PerformanceHistory::load((int) $context->setting('lookback_days', 90), (int) $context->setting('minimum_sample', 5), lmsScope: $context->lead->currentLmsScope());
        $rampDays = (int) $context->setting('ramp_days', 30);
        $rampFloor = (float) $context->setting('ramp_floor', 0.25);

        $values = $workload = $rampUp = [];

        foreach ($eligible as $candidate) {
            foreach (array_keys($weights) as $key) {
                $values[$candidate->lmsEmployeeId][$key] = round($this->factors->get($key)?->value($candidate, $history) ?? 0.0, 4);
            }

            $workload[$candidate->lmsEmployeeId] = $candidate->workloadFactor();
            $rampUp[$candidate->lmsEmployeeId] = $candidate->rampUpFactor($rampDays, $rampFloor, $today);
        }

        $scores = $this->scorer->score($values, $weights, (float) $context->setting('minimum_score', 10), (float) $context->setting('gamma', 1), $workload, $rampUp);

        $snapshot = array_map(fn (AssignmentCandidate $candidate): array => [
            ...$candidate->toArray(),
            'factors' => $values[$candidate->lmsEmployeeId],
            'workload_factor' => round($workload[$candidate->lmsEmployeeId], 4),
            'ramp_up_factor' => round($rampUp[$candidate->lmsEmployeeId], 4),
            'score' => round($scores[$candidate->lmsEmployeeId]['score'], 4),
            'adjusted_score' => round($scores[$candidate->lmsEmployeeId]['adjusted'], 4),
            'probability' => round($scores[$candidate->lmsEmployeeId]['probability'], 4),
        ], $eligible);

        return ['eligible' => $eligible, 'scores' => $scores, 'snapshot' => $snapshot];
    }

    /**
     * The employee whose cumulative probability band holds the draw (0–100),
     * in candidate order; null when every probability is zero.
     *
     * @param  list<AssignmentCandidate>  $eligible
     * @param  array<string, array{probability: float}>  $scores
     */
    public static function draw(array $eligible, array $scores, float $draw): ?AssignmentCandidate
    {
        $cumulative = 0.0;
        $chosen = null;

        foreach ($eligible as $candidate) {
            $probability = $scores[$candidate->lmsEmployeeId]['probability'] ?? 0.0;

            if ($probability <= 0) {
                continue;
            }

            $cumulative += $probability;
            $chosen = $candidate;

            if ($draw < $cumulative) {
                break;
            }
        }

        return $chosen;
    }
}
