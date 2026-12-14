<?php

namespace App\Services\Distribution\Strategies;

use App\Services\Distribution\AssignmentCandidate;
use App\Services\Distribution\CandidateDirectory;
use App\Services\Distribution\RoutingContext;
use App\Services\Distribution\StrategyResult;

/**
 * First come, first served: among eligible employees with free capacity,
 * the one who has waited longest since their last lead (never assigned
 * first), then the fewest leads today, then the lowest ID. This rotates
 * leads fairly without randomness.
 */
class FcfsStrategy implements Strategy
{
    public function __construct(private CandidateDirectory $directory) {}

    public function decide(RoutingContext $context): StrategyResult
    {
        $lookup = $this->directory->for($context->lead);

        if ($lookup->problem !== null) {
            return StrategyResult::unavailable($lookup->problem);
        }

        $snapshot = array_map(fn (AssignmentCandidate $candidate): array => [
            ...$candidate->toArray(),
            'has_capacity' => $candidate->hasCapacity(),
            'excluded' => in_array($candidate->lmsEmployeeId, $context->excludedEmployeeIds, true),
        ], $lookup->candidates);

        $chosen = $this->choose($lookup->candidates, $context);

        if ($chosen === null) {
            return StrategyResult::noCandidate('No eligible employee has free capacity.', $snapshot);
        }

        return StrategyResult::assign($chosen, $snapshot, reason: 'Waited longest since their last lead.');
    }

    /**
     * The employee with free capacity, not excluded, who has waited longest
     * since their last lead (never assigned first), then with the fewest
     * leads today.
     *
     * @param  list<AssignmentCandidate>  $candidates
     */
    public function choose(array $candidates, RoutingContext $context): ?AssignmentCandidate
    {
        $eligible = array_values(array_filter(
            $candidates,
            fn (AssignmentCandidate $candidate): bool => $candidate->hasCapacity() && ! in_array($candidate->lmsEmployeeId, $context->excludedEmployeeIds, true),
        ));

        usort($eligible, fn (AssignmentCandidate $a, AssignmentCandidate $b): int => [
            $a->lastAssignedAt?->getTimestamp() ?? PHP_INT_MIN, $a->assignedToday, $a->lmsEmployeeId,
        ] <=> [
            $b->lastAssignedAt?->getTimestamp() ?? PHP_INT_MIN, $b->assignedToday, $b->lmsEmployeeId,
        ]);

        return $eligible[0] ?? null;
    }
}
