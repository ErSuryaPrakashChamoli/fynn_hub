<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum SeoDevice: string implements HasLabel
{
    case Desktop = 'desktop';
    case Mobile = 'mobile';

    public function getLabel(): string
    {
        return $this->name;
    }
}
