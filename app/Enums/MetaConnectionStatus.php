<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum MetaConnectionStatus: string implements HasColor, HasLabel
{
    case Unchecked = 'unchecked';
    case Active = 'active';
    case Expiring = 'expiring';
    case Invalid = 'invalid';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Expiring => 'warning',
            self::Invalid => 'danger',
            self::Unchecked => 'gray',
        };
    }
}
