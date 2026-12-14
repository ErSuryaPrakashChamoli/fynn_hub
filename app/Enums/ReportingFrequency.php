<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ReportingFrequency: string implements HasLabel
{
    case Weekly = 'weekly';
    case Fortnightly = 'fortnightly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';

    public function getLabel(): string
    {
        return $this->name;
    }
}
