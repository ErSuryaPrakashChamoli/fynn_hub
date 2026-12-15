<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How often a proposal line is charged: every month (a retainer, which
 * becomes a service agreement) or once (set-up, a project, a shoot).
 */
enum ChargeFrequency: string implements HasLabel
{
    case Monthly = 'monthly';
    case OneTime = 'one_time';

    public function getLabel(): string
    {
        return match ($this) {
            self::Monthly => 'Monthly',
            self::OneTime => 'One-time',
        };
    }
}
