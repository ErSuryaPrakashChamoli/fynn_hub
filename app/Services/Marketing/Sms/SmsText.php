<?php

namespace App\Services\Marketing\Sms;

/**
 * Whether a text fits the GSM 7-bit alphabet (160 characters a part) or
 * must be sent as Unicode (70 characters a part).
 */
final class SmsText
{
    private const string Gsm = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà^{}\\[~]|€";

    public static function needsUnicode(string $text): bool
    {
        foreach (mb_str_split($text) as $character) {
            if (! str_contains(self::Gsm, $character)) {
                return true;
            }
        }

        return false;
    }
}
