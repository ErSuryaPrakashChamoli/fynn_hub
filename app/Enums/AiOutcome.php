<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What came of one request to the AI service. Every request that reaches
 * the service is recorded with its outcome and token counts.
 */
enum AiOutcome: string implements HasColor, HasLabel
{
    case Succeeded = 'succeeded';
    case Refused = 'refused';
    case Incomplete = 'incomplete';
    case Busy = 'busy';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Succeeded => 'Drafted',
            self::Refused => 'Declined by the AI',
            self::Incomplete => 'Cut short',
            self::Busy => 'Service busy',
            self::Failed => 'Failed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Succeeded => 'success',
            self::Refused, self::Incomplete, self::Busy => 'warning',
            self::Failed => 'danger',
        };
    }
}
