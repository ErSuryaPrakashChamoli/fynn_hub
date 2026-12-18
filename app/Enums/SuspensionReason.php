<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Why an organization is suspended. A new payment lifts only the
 * suspension a lapsed subscription caused, never one the platform decided.
 */
enum SuspensionReason: string implements HasLabel
{
    case Subscription = 'subscription';
    case Platform = 'platform';

    public function getLabel(): string
    {
        return match ($this) {
            self::Subscription => 'Subscription ended',
            self::Platform => 'Suspended by the platform',
        };
    }
}
