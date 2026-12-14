<?php

namespace App\Support;

/**
 * Reads amounts typed or picked in forms: "500000", "5,00,000", "Rs. 5 lakh",
 * "1.5 crore", "50k". Ranges and anything unreadable give null.
 */
final class AmountParser
{
    public static function parse(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return $value >= 0 ? (float) $value : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = strtolower(trim($value));

        if ($text === '' || preg_match('/\d\s*(-|to|–)\s*\d/u', $text) === 1) {
            return null;
        }

        $multiplier = match (true) {
            preg_match('/\b(crore|crores|cr)\b/', $text) === 1 => 10_000_000,
            preg_match('/\b(lakh|lakhs|lac|lacs|l)\b/', $text) === 1 => 100_000,
            preg_match('/\d\s*k\b/', $text) === 1 => 1_000,
            default => 1,
        };

        $number = preg_replace('/[^0-9.]/', '', str_replace(',', '', $text));

        if ($number === null || $number === '' || ! is_numeric($number)) {
            return null;
        }

        return round((float) $number * $multiplier, 2);
    }
}
