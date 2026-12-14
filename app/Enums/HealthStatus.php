<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum HealthStatus: string implements HasColor, HasLabel
{
    case Up = 'up';
    case Degraded = 'degraded';
    case Down = 'down';
    case NotConfigured = 'not_configured';

    public function getLabel(): string
    {
        return match ($this) {
            self::NotConfigured => 'Not configured',
            default => ucfirst($this->value),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Up => 'success',
            self::Degraded => 'warning',
            self::Down => 'danger',
            self::NotConfigured => 'gray',
        };
    }
}
