<?php

namespace App\Services\Distribution\Strategies;

use App\Services\Distribution\RoutingContext;
use App\Services\Distribution\StrategyResult;

/**
 * The LMS assigns the lead by its own rules (FLI's behaviour before
 * distribution policies existed).
 */
class LmsDirectStrategy implements Strategy
{
    public function decide(RoutingContext $context): StrategyResult
    {
        return StrategyResult::leaveToLms();
    }
}
