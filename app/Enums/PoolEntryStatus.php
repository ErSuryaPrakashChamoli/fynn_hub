<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PoolEntryStatus: string implements HasColor, HasLabel
{
    case Open = 'open';
    case Claimed = 'claimed';
    case Expired = 'expired';
    case Withdrawn = 'withdrawn';

    public function getLabel(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Claimed => 'Claimed',
            self::Expired => 'Expired',
            self::Withdrawn => 'Withdrawn',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::Claimed => 'success',
            self::Expired, self::Withdrawn => 'gray',
        };
    }
}
