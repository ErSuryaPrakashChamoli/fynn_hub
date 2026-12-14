<?php

namespace App\Services\Distribution\Strategies;

use App\Services\Distribution\RoutingContext;
use App\Services\Distribution\StrategyResult;
use Carbon\CarbonImmutable;

/**
 * Publishes the lead to the open pool for `claim_window_minutes` (default
 * 15). The first eligible employee whose claim is accepted gets it.
 */
class OpenPoolStrategy implements Strategy
{
    public function decide(RoutingContext $context): StrategyResult
    {
        return StrategyResult::pool('open', CarbonImmutable::now()->addMinutes(max(1, (int) $context->setting('claim_window_minutes', 15))));
    }
}
