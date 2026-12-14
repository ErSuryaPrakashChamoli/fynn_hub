<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum StatusHistoryKind: string implements HasLabel
{
    case Intake = 'intake';
    case Distribution = 'distribution';
    case Lms = 'lms';

    public function getLabel(): string
    {
        return match ($this) {
            self::Lms => 'LMS',
            default => ucfirst($this->value),
        };
    }
}
