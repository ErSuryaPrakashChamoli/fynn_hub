<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Why a message was not sent to a person.
 */
enum SkipReason: string implements HasLabel
{
    case NoConsent = 'no_consent';
    case Refused = 'refused';
    case NoAddress = 'no_address';
    case FrequencyCap = 'frequency_cap';
    case Cancelled = 'cancelled';
    case Suppressed = 'suppressed';

    public function getLabel(): string
    {
        return match ($this) {
            self::NoConsent => 'No marketing consent',
            self::Refused => 'Refused or unsubscribed',
            self::NoAddress => 'No address for this channel',
            self::FrequencyCap => 'Already messaged enough this week',
            self::Cancelled => 'Campaign cancelled',
            self::Suppressed => 'Address bounced, complained or was suppressed',
        };
    }
}
