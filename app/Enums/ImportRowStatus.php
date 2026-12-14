<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ImportRowStatus: string implements HasColor, HasLabel
{
    case Created = 'created';
    case Repeat = 'repeat';
    case AlreadyImported = 'already_imported';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Created => 'New lead',
            self::Repeat => 'Added to an existing lead',
            self::AlreadyImported => 'Already imported',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Created => 'success',
            self::Repeat, self::AlreadyImported => 'info',
            self::Failed => 'danger',
        };
    }
}
