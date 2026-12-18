<?php

namespace App\Support;

use App\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * Turnaround counted in an organization's working days: those it set (else
 * Monday to Friday), without its holidays.
 */
final class WorkingDays
{
    /**
     * The moment the given number of working days after $from: the same
     * time of day, moved past days off. Work arriving on a day off starts
     * counting on the next working day.
     */
    public static function add(CarbonImmutable $from, int $days, ?Organization $organization = null): CarbonImmutable
    {
        $isDayOff = fn (CarbonImmutable $date): bool => $organization === null ? $date->isWeekend() : ! $organization->isWorkingDay($date, [1, 2, 3, 4, 5]);
        $date = $from;

        while ($isDayOff($date)) {
            $date = $date->addDay()->startOfDay();
        }

        for ($counted = 0; $counted < $days;) {
            $date = $date->addDay();

            if (! $isDayOff($date)) {
                $counted++;
            }
        }

        return $date;
    }
}
