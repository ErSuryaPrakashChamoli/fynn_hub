<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum DeliveryStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Retrying = 'retrying';
    case Delivered = 'delivered';
    case Duplicate = 'duplicate';
    case Rejected = 'rejected';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isFinal(): bool
    {
        return in_array($this, [self::Delivered, self::Duplicate, self::Rejected, self::Failed, self::Cancelled], true);
    }

    public function isDue(): bool
    {
        return in_array($this, [self::Pending, self::Retrying], true);
    }

    public function getLabel(): string
    {
        return str($this->name)->headline()->toString();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Delivered => 'success',
            self::Duplicate => 'info',
            self::Pending, self::Sending, self::Retrying => 'warning',
            self::Rejected, self::Failed => 'danger',
            self::Cancelled => 'gray',
        };
    }
}
