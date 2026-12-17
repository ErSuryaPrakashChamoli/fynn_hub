<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Turnaround counted in working days, Monday to Friday. Public holidays
 * are not known, so they count as working days.
 */
final class WorkingDays
{
    /**
     * The moment the given number of working days after $from: the same
     * time of day, moved past the weekend. Work arriving on a weekend
     * starts counting on Monday.
     */
    public static function add(CarbonImmutable $from, int $days): CarbonImmutable
    {
        $date = $from;

        while ($date->isWeekend()) {
            $date = $date->addDay()->startOfDay();
        }

        for ($counted = 0; $counted < $days;) {
            $date = $date->addDay();

            if (! $date->isWeekend()) {
                $counted++;
            }
        }

        return $date;
    }
}
