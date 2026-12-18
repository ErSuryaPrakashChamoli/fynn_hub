<?php

namespace App\Enums;

use Carbon\CarbonImmutable;
use Filament\Support\Contracts\HasLabel;

/**
 * How often a subscription is paid for.
 */
enum BillingInterval: string implements HasLabel
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    /**
     * The end of a period starting at the moment. A month from 31 January
     * ends on the last day of February, not in March.
     */
    public function after(CarbonImmutable $start): CarbonImmutable
    {
        return match ($this) {
            self::Monthly => $start->addMonthNoOverflow(),
            self::Yearly => $start->addYearNoOverflow(),
        };
    }
}
