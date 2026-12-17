<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a PageSpeed Insights check stands.
 */
enum SeoSpeedCheckStatus: string implements HasColor, HasLabel
{
    case Queued = 'queued';
    case Completed = 'completed';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Queued => 'Waiting',
            self::Completed => 'Checked',
            self::Failed => 'Could not check',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Queued => 'gray',
            self::Completed => 'success',
            self::Failed => 'danger',
        };
    }
}
