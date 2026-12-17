<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a project is: planned → active ⇄ on hold → completed, or cancelled
 * before it completes. A completed or cancelled project can be reopened.
 */
enum ProjectStatus: string implements HasColor, HasLabel
{
    case Planned = 'planned';
    case Active = 'active';
    case OnHold = 'on_hold';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::OnHold => 'On hold',
            default => $this->name,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Planned, self::Cancelled => 'gray',
            self::Active => 'info',
            self::OnHold => 'warning',
            self::Completed => 'success',
        };
    }

    /**
     * Planned, active or on hold: work can still be done on it.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Planned, self::Active, self::OnHold], true);
    }

    /**
     * @return list<self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Planned => [self::Active, self::Cancelled],
            self::Active => [self::OnHold, self::Completed, self::Cancelled],
            self::OnHold => [self::Active, self::Cancelled],
            self::Completed, self::Cancelled => [self::Active],
        };
    }

    public function canMoveTo(self $status): bool
    {
        return in_array($status, $this->nextStatuses(), true);
    }
}
