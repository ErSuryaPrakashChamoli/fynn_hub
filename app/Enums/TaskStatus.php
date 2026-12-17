<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A task (of a project or a content item): to do → in progress → done, or
 * cancelled. Done and cancelled tasks can be reopened.
 */
enum TaskStatus: string implements HasColor, HasLabel
{
    case ToDo = 'to_do';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::ToDo => 'To do',
            self::InProgress => 'In progress',
            default => $this->name,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::ToDo, self::Cancelled => 'gray',
            self::InProgress => 'info',
            self::Done => 'success',
        };
    }

    /**
     * To do or in progress: the work is still owed.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::ToDo, self::InProgress], true);
    }

    /**
     * @return list<self>
     */
    public static function openStatuses(): array
    {
        return [self::ToDo, self::InProgress];
    }
}
