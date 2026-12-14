<?php

namespace App\Services\Distribution;

use App\Enums\DistributionStrategy;
use App\Services\Distribution\Strategies\FcfsStrategy;
use App\Services\Distribution\Strategies\LmsDirectStrategy;
use App\Services\Distribution\Strategies\OddHourPoolStrategy;
use App\Services\Distribution\Strategies\OpenPoolStrategy;
use App\Services\Distribution\Strategies\Strategy;
use App\Services\Distribution\Strategies\WeightedStrategy;

class StrategyRegistry
{
    /**
     * @var array<string, class-string<Strategy>>
     */
    public const array Strategies = [
        'lms_direct' => LmsDirectStrategy::class,
        'fcfs' => FcfsStrategy::class,
        'weighted' => WeightedStrategy::class,
        'open_pool' => OpenPoolStrategy::class,
        'odd_hour_pool' => OddHourPoolStrategy::class,
    ];

    public function for(DistributionStrategy $strategy): Strategy
    {
        return app(self::Strategies[$strategy->value]);
    }
}
