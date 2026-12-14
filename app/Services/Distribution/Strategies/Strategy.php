<?php

namespace App\Services\Distribution\Strategies;

use App\Services\Distribution\RoutingContext;
use App\Services\Distribution\StrategyResult;

interface Strategy
{
    public function decide(RoutingContext $context): StrategyResult;
}
