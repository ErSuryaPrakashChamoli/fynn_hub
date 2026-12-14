<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ReviewDecision: string implements HasColor, HasLabel
{
    case Approved = 'approved';
    case ChangesRequested = 'changes_requested';

    public function getLabel(): string
    {
        return $this === self::ChangesRequested ? 'Changes requested' : 'Approved';
    }

    public function getColor(): string
    {
        return $this === self::Approved ? 'success' : 'danger';
    }
}
