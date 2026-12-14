<?php

namespace App\Services\Distribution\Strategies;

use App\Services\Distribution\RoutingContext;
use App\Services\Distribution\StrategyResult;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Outside working hours: publishes the lead to the odd-hour pool until the
 * next `release_at` time (default 09:30) in the organization's timezone
 * that is not one of its holidays, when unclaimed leads go to the fallback
 * strategy.
 */
class OddHourPoolStrategy implements Strategy
{
    public function decide(RoutingContext $context): StrategyResult
    {
        $timezone = TenantContext::organization()?->timezone ?? config('app.timezone');
        [$hour, $minute] = array_map(intval(...), explode(':', (string) $context->setting('release_at', '09:30')) + [0, 0]);

        $now = CarbonImmutable::now($timezone);
        $release = $now->setTime($hour, $minute);

        if ($release->lessThanOrEqualTo($now)) {
            $release = $release->addDay();
        }

        for ($day = 0; $day < 31 && TenantContext::organization()?->isHoliday($release) === true; $day++) {
            $release = $release->addDay();
        }

        $minimumWindow = $now->addMinutes(max(1, (int) $context->setting('claim_window_minutes', 15)));

        return StrategyResult::pool('odd_hour', $release->max($minimumWindow)->utc());
    }
}
