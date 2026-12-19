<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What an ad platform made of a conversion after it took it. `Unknown`
 * means it never said, which counts as neither accepted nor refused.
 */
enum ConversionResult: string implements HasColor, HasLabel
{
    case Waiting = 'waiting';
    case Accepted = 'accepted';
    case Refused = 'refused';
    case Unknown = 'unknown';

    public function getLabel(): string
    {
        return match ($this) {
            self::Waiting => 'Result awaited',
            self::Accepted => 'Accepted',
            self::Refused => 'Refused',
            self::Unknown => 'Not known',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Waiting => 'warning',
            self::Accepted => 'success',
            self::Refused => 'danger',
            self::Unknown => 'gray',
        };
    }
}
