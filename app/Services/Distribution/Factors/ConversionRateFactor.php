<?php

namespace App\Services\Distribution\Factors;

use App\Services\Distribution\AssignmentCandidate;

class ConversionRateFactor implements PerformanceFactor
{
    public function key(): string
    {
        return 'conversion_rate';
    }

    public function label(): string
    {
        return 'Disbursal rate';
    }

    public function description(): string
    {
        return 'Share of the employee\'s recent leads that the LMS reports as disbursed.';
    }

    public function value(AssignmentCandidate $candidate, PerformanceHistory $history): float
    {
        return $history->rate($candidate->lmsEmployeeId, 'disbursed');
    }
}
