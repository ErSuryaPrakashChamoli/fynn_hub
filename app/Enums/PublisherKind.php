<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How posts reach an account: a team member posts by hand and confirms
 * with the link, or FynnHub posts through the platform's API.
 */
enum PublisherKind: string implements HasLabel
{
    case Manual = 'manual';
    case MetaGraph = 'meta_graph';
    case GoogleBusinessProfile = 'google_business_profile';

    public function getLabel(): string
    {
        return match ($this) {
            self::Manual => 'By hand, confirmed with the link',
            self::MetaGraph => 'Automatically through Meta (connected Page)',
            self::GoogleBusinessProfile => 'Automatically through Google (connected Google account)',
        };
    }
}
