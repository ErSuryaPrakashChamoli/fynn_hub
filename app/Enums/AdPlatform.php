<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where an ad account runs. Spend from any platform can be imported from
 * its exports; Meta, Google Ads, LinkedIn and Microsoft Advertising spend
 * can also be read through their APIs (see `AdDataSource`).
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

    /**
     * The platform's name in sentences, such as "Read spend from Google Ads".
     */
    public function shortName(): string
    {
        return match ($this) {
            self::Meta => 'Meta',
            self::Google => 'Google Ads',
            self::LinkedIn => 'LinkedIn',
            self::Microsoft => 'Microsoft Advertising',
            self::Other => 'the platform',
        };
    }
}
