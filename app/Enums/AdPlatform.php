<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where an ad account runs. Spend from any platform can be imported from
 * its exports; Meta spend can also be read through the Marketing API.
 */
enum AdPlatform: string implements HasLabel
{
    case Meta = 'meta';
    case Google = 'google';
    case LinkedIn = 'linkedin';
    case Microsoft = 'microsoft';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Meta => 'Meta (Facebook and Instagram)',
            self::Google => 'Google Ads',
            self::LinkedIn => 'LinkedIn',
            self::Microsoft => 'Microsoft Advertising',
            self::Other => 'Other',
        };
    }
}
