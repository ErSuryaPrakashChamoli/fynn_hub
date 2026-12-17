<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where figures of a post or social account come from: read from the
 * platform by the daily sync, or entered by a member from what the
 * platform's insights show.
 */
enum InsightSource: string implements HasLabel
{
    case Synced = 'synced';
    case Entered = 'entered';

    public function getLabel(): string
    {
        return match ($this) {
            self::Synced => 'Read from the platform',
            self::Entered => 'Entered from the platform\'s insights',
        };
    }

    /**
     * A short description naming the platform, as "Facebook" or
     * "entered from Instagram insights".
     */
    public function describe(SocialPlatform $platform): string
    {
        return match ($this) {
            self::Synced => 'read from '.$platform->getLabel(),
            self::Entered => 'entered from '.$platform->getLabel().' insights',
        };
    }
}
