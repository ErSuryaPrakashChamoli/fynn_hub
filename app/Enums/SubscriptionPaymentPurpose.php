<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What an online payment does to the subscription once it arrives.
 */
enum SubscriptionPaymentPurpose: string implements HasLabel
{
    /** A new period from the payment on: the first one, or after an end. */
    case Start = 'start';

    /** The period after the last one, without a gap. */
    case Renewal = 'renewal';

    /** A larger plan from the payment on, less what is left of the old one. */
    case Upgrade = 'upgrade';

    public function getLabel(): string
    {
        return match ($this) {
            self::Start => 'New subscription',
            self::Renewal => 'Next period',
            self::Upgrade => 'Larger plan',
        };
    }
}
