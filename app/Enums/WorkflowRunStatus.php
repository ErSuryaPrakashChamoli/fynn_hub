<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A lead's way through a workflow: under way, done (all steps, or a
 * condition ended it), left because it met the exit rules, or stopped when
 * the workflow was archived.
 */
enum WorkflowRunStatus: string implements HasColor, HasLabel
{
    case Active = 'active';
    case Completed = 'completed';
    case Exited = 'exited';
    case Stopped = 'stopped';

    public function getLabel(): string
    {
        return match ($this) {
            self::Active => 'In progress',
            self::Completed => 'Completed',
            self::Exited => 'Reached the goal',
            self::Stopped => 'Stopped',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'info',
            self::Completed => 'success',
            self::Exited => 'success',
            self::Stopped => 'gray',
        };
    }
}
