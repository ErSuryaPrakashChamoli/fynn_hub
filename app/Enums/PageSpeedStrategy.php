<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The device Google PageSpeed Insights tests a page as.
 */
enum PageSpeedStrategy: string implements HasLabel
{
    case Mobile = 'mobile';
    case Desktop = 'desktop';

    public function getLabel(): string
    {
        return match ($this) {
            self::Mobile => 'Mobile',
            self::Desktop => 'Desktop',
        };
    }
}
