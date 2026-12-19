<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an online payment for a subscription stands.
 */
enum SubscriptionPaymentStatus: string implements HasColor, HasDescription, HasLabel
{
    case Open = 'open';
    case Paid = 'paid';
    case Attention = 'attention';
    case Handled = 'handled';
    case Closed = 'closed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Attention => 'Needs attention',
            default => ucfirst($this->value),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Open => 'The payment page is open; nothing has been paid yet.',
            self::Paid => 'Paid, and the subscription changed.',
            self::Attention => 'Paid, but the subscription could not be changed.',
            self::Handled => 'Paid, and settled by the platform team by hand.',
            self::Closed => 'Not paid: the page ran out or was replaced.',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'info',
            self::Paid => 'success',
            self::Attention => 'danger',
            self::Handled, self::Closed => 'gray',
        };
    }

    /**
     * Whether a payment can still arrive. A closed page can have been paid
     * in the moment before it was closed.
     */
    public function awaitsPayment(): bool
    {
        return in_array($this, [self::Open, self::Closed], true);
    }
}
