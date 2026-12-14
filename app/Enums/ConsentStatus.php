<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ConsentStatus: string implements HasColor, HasLabel
{
    case Granted = 'granted';
    case Denied = 'denied';
    case Withdrawn = 'withdrawn';

    public function getLabel(): string
    {
        return $this->name;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Granted => 'success',
            self::Denied, self::Withdrawn => 'danger',
        };
    }

    public function allows(): bool
    {
        return $this === self::Granted;
    }
}
