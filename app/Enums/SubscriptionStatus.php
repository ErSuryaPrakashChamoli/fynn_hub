<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an organization's subscription stands. An unpaid one passes
 * through past due (everything still works) and grace (no new members or
 * workspaces) before it is cancelled and the organization is suspended.
 */
enum SubscriptionStatus: string implements HasColor, HasDescription, HasLabel
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Grace = 'grace';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Trialing => 'Trial',
            self::PastDue => 'Past due',
            default => ucfirst($this->value),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Trialing => 'Trying FLI before choosing a plan.',
            self::Active => 'Paid, or managed by the platform.',
            self::PastDue => 'The last period ended without a payment. Everything still works.',
            self::Grace => 'Nothing is lost, but no members or workspaces can be added until a plan is paid for.',
            self::Cancelled => 'Ended. The organization is suspended and its data is kept.',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Trialing => 'info',
            self::Active => 'success',
            self::PastDue => 'warning',
            self::Grace => 'danger',
            self::Cancelled => 'gray',
        };
    }
}
