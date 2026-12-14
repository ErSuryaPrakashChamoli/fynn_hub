<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum SocialAccountStatus: string implements HasColor, HasLabel
{
    case Active = 'active';
    case NeedsAttention = 'needs_attention';
    case Disabled = 'disabled';

    public function getLabel(): string
    {
        return $this === self::NeedsAttention ? 'Needs attention' : $this->name;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::NeedsAttention => 'danger',
            self::Disabled => 'gray',
        };
    }
}
