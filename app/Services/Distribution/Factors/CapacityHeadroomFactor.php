<?php

namespace App\Services\Distribution\Factors;

use App\Services\Distribution\AssignmentCandidate;

class CapacityHeadroomFactor implements PerformanceFactor
{
    public function key(): string
    {
        return 'capacity_headroom';
    }

    public function label(): string
    {
        return 'Free capacity';
    }

    public function description(): string
    {
        return 'Share of the employee\'s active-lead limit still free, as the LMS reports it.';
    }

    public function value(AssignmentCandidate $candidate, PerformanceHistory $history): float
    {
        return $candidate->workloadFactor() * 100;
    }
}
