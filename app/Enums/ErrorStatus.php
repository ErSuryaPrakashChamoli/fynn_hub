<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a group of errors stands. One that was resolved opens again when
 * it comes back; an ignored one is only counted.
 */
enum ErrorStatus: string implements HasColor, HasLabel
{
    case Open = 'open';
    case Resolved = 'resolved';
    case Ignored = 'ignored';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'danger',
            self::Resolved => 'success',
            self::Ignored => 'gray',
        };
    }
}
