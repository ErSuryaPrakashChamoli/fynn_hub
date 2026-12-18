<?php

namespace App\Services\Distribution\Strategies;

use App\Services\Distribution\RoutingContext;
use App\Services\Distribution\StrategyResult;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Outside working hours: publishes the lead to the odd-hour pool until the
 * next `release_at` time (else when its working hours start, else 09:30) in
 * the organization's timezone on one of its working days, when unclaimed
 * leads go to the fallback strategy.
 */
class OddHourPoolStrategy implements Strategy
{
    public function decide(RoutingContext $context): StrategyResult
    {
        $organization = TenantContext::organization();
        $timezone = $organization?->timezone ?? config('app.timezone');
        $releaseAt = $context->setting('release_at') ?? $organization?->workingHours()['from'] ?? '09:30';
        [$hour, $minute] = array_map(intval(...), explode(':', (string) $releaseAt) + [0, 0]);

        $now = CarbonImmutable::now($timezone);
        $release = $now->setTime($hour, $minute);

        if ($release->lessThanOrEqualTo($now)) {
            $release = $release->addDay();
        }

        for ($day = 0; $day < 31 && $organization?->isWorkingDay($release) === false; $day++) {
            $release = $release->addDay();
        }

        $minimumWindow = $now->addMinutes(max(1, (int) $context->setting('claim_window_minutes', 15)));

        return StrategyResult::pool('odd_hour', $release->max($minimumWindow)->utc());
    }
}
