<?php

namespace App\Services\Distribution\Factors;

use App\Services\Distribution\AssignmentCandidate;

class LmsRatingFactor implements PerformanceFactor
{
    public function key(): string
    {
        return 'lms_rating';
    }

    public function label(): string
    {
        return 'LMS rating';
    }

    public function description(): string
    {
        return 'The 0–100 rating the LMS gives the employee (50 when it gives none).';
    }

    public function value(AssignmentCandidate $candidate, PerformanceHistory $history): float
    {
        return $candidate->rating ?? 50.0;
    }
}
