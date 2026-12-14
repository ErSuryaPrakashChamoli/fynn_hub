<?php

namespace App\Filament\Support;

use Carbon\CarbonImmutable;

/**
 * Month choices for delivery screens, keyed YYYY-MM, newest first.
 */
class Months
{
    /**
     * @return array<string, string>
     */
    public static function options(int $back = 12, int $ahead = 2): array
    {
        $options = [];
        $start = CarbonImmutable::now()->startOfMonth();

        for ($offset = $ahead; $offset >= -$back; $offset--) {
            $month = $start->addMonths($offset);
            $options[$month->format('Y-m')] = $month->format('M Y');
        }

        return $options;
    }

    /**
     * The first day of a YYYY-MM month, or of this month when invalid.
     */
    public static function parse(?string $value): CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1
            ? CarbonImmutable::createFromFormat('Y-m-d', $value.'-01')->startOfDay()
            : CarbonImmutable::now()->startOfMonth()->startOfDay();
    }
}
