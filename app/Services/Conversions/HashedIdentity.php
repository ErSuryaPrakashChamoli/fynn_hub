<?php

namespace App\Services\Conversions;

use Illuminate\Support\Str;

/**
 * Contact details in the form each platform matches on: normalised as its
 * documentation says, then SHA-256 in lower-case hex. The plain values
 * never leave FLI.
 */
final class HashedIdentity
{
    /**
     * Meta: trimmed and lower-cased.
     */
    public static function metaEmail(string $email): string
    {
        return hash('sha256', Str::lower(trim($email)));
    }

    /**
     * Meta: digits only, with the country code.
     */
    public static function metaPhone(string $mobile): string
    {
        return hash('sha256', '91'.$mobile);
    }

    /**
     * Google Analytics: trimmed and lower-cased, without the dots before
     * the @ of a gmail.com or googlemail.com address.
     */
    public static function googleAnalyticsEmail(string $email): string
    {
        [$local, $domain] = self::split($email);

        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
        }

        return hash('sha256', $local.'@'.$domain);
    }

    /**
     * Google Ads (Data Manager API): without any whitespace and lower-cased;
     * for a gmail.com or googlemail.com address also without the dots and
     * any "+" suffix before the @.
     */
    public static function googleAdsEmail(string $email): string
    {
        [$local, $domain] = self::split((string) preg_replace('/\s+/', '', $email));

        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', Str::before($local, '+'));
        }

        return hash('sha256', $local.'@'.$domain);
    }

    /**
     * Google: E.164, with the plus sign.
     */
    public static function googlePhone(string $mobile): string
    {
        return hash('sha256', '+91'.$mobile);
    }

    public static function sha256(string $value): string
    {
        return hash('sha256', $value);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function split(string $email): array
    {
        $email = Str::lower(trim($email));

        return [Str::beforeLast($email, '@'), Str::afterLast($email, '@')];
    }
}
