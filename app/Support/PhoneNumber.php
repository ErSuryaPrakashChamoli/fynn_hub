<?php

namespace App\Support;

/**
 * Indian mobile numbers, normalised to the 10-digit form the LMS stores.
 */
final class PhoneNumber
{
    /**
     * "+91 98765-43210", "098765 43210" and "919876543210" all become
     * "9876543210". Anything that is not a valid Indian mobile is null.
     */
    public static function normalise(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value) ?? '';

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            $digits = substr($digits, 2);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        return preg_match('/^[6-9]\d{9}$/', $digits) === 1 ? $digits : null;
    }
}
