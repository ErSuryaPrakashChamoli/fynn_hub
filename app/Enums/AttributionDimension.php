<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What touchpoints are grouped by in the attribution report.
 */
enum AttributionDimension: string implements HasLabel
{
    case Source = 'source';
    case Channel = 'channel';
    case Campaign = 'campaign';
    case SourceMedium = 'source_medium';
    case LandingPage = 'landing_page';

    public function getLabel(): string
    {
        return match ($this) {
            self::Source => 'Lead source',
            self::Channel => 'Channel',
            self::Campaign => 'Campaign',
            self::SourceMedium => 'UTM source / medium',
            self::LandingPage => 'Landing page',
        };
    }
}
