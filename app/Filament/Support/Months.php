<?php

namespace App\Filament\Support;

use Carbon\CarbonImmutable;

/**
 * Month choices for delivery screens and reports, keyed YYYY-MM, newest
 * first. Months follow the application's timezone unless one is given.
 */
class Months
{
    /**
     * @return array<string, string>
     */
    public static function options(int $back = 12, int $ahead = 2, ?string $timezone = null): array
    {
        $options = [];
        $start = CarbonImmutable::now($timezone)->startOfMonth();

        for ($offset = $ahead; $offset >= -$back; $offset--) {
            $month = $start->addMonths($offset);
            $options[$month->format('Y-m')] = $month->format('M Y');
        }

        return $options;
    }

    /**
     * The first day of a YYYY-MM month, or of this month when invalid.
     */
    public static function parse(?string $value, ?string $timezone = null): CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1
            ? CarbonImmutable::createFromFormat('Y-m-d', $value.'-01', $timezone)->startOfDay()
            : CarbonImmutable::now($timezone)->startOfMonth()->startOfDay();
    }
}
