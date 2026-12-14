<?php

namespace App\Services\Distribution\Factors;

use App\Services\Distribution\AssignmentCandidate;

/**
 * One input x_ij of the weighted score: a value from 0 to 100 for each
 * candidate. Factors are PHP classes registered in FactorRegistry;
 * administrators choose and weight them but cannot add code.
 */
interface PerformanceFactor
{
    public function key(): string;

    public function label(): string;

    public function description(): string;

    public function value(AssignmentCandidate $candidate, PerformanceHistory $history): float;
}
