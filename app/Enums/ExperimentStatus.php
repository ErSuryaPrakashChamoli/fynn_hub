<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ExperimentStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Running = 'running';
    case Stopped = 'stopped';

    public function getLabel(): string
    {
        return $this->name;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Running => 'success',
            self::Stopped => 'warning',
        };
    }
}
