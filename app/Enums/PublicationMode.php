<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PublicationMode: string implements HasLabel
{
    case Automatic = 'automatic';
    case Manual = 'manual';

    public function getLabel(): string
    {
        return $this === self::Automatic ? 'Automatic' : 'By hand';
    }
}
