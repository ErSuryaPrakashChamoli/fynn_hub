<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum WorkflowStepType: string implements HasLabel
{
    case Wait = 'wait';
    case Send = 'send';
    case Condition = 'condition';
    case Notify = 'notify';

    public function getLabel(): string
    {
        return match ($this) {
            self::Wait => 'Wait',
            self::Send => 'Send a message',
            self::Condition => 'Check a condition',
            self::Notify => 'Notify the team',
        };
    }
}
