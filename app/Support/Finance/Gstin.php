<?php

namespace App\Support\Finance;

/**
 * Indian GST identification numbers: two digits of state code, the
 * holder's PAN, an entity number, "Z" and a check character computed over
 * the first fourteen (mod 36). A valid format with a wrong check character
 * is a typo.
 */
final class Gstin
{
    private const Characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    private const Pattern = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    public static function normalise(?string $value): string
    {
        return strtoupper(preg_replace('/\s+/', '', (string) $value) ?? '');
    }

    public static function isValid(?string $value): bool
    {
        $gstin = self::normalise($value);

        return preg_match(self::Pattern, $gstin) === 1
            && GstStates::exists(substr($gstin, 0, 2))
            && $gstin[14] === self::checkCharacter($gstin);
    }

    /**
     * The state a valid GSTIN is registered in, or null.
     */
    public static function stateCode(?string $value): ?string
    {
        return self::isValid($value) ? substr(self::normalise($value), 0, 2) : null;
    }

    private static function checkCharacter(string $gstin): string
    {
        $sum = 0;

        for ($index = 0; $index < 14; $index++) {
            $product = strpos(self::Characters, $gstin[$index]) * (($index % 2) + 1);
            $sum += intdiv($product, 36) + $product % 36;
        }

        return self::Characters[(36 - $sum % 36) % 36];
    }
}
