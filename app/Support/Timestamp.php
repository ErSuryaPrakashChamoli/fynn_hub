<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Times received from other systems. Eloquent stores a date's wall-clock
 * time without converting it, so a time sent with an offset (the website
 * and LMS send +05:30) must be converted to the application timezone before
 * it is stored, or it is saved 5½ hours off.
 */
final class Timestamp
{
    /**
     * The moment in the application timezone; null when absent or unreadable.
     */
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->setTimezone((string) config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
}
