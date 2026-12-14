<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum ProspectLostReason: string implements HasLabel
{
    case Price = 'price';
    case Competitor = 'competitor';
    case NoBudget = 'no_budget';
    case NoResponse = 'no_response';
    case NotAFit = 'not_a_fit';
    case Timing = 'timing';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Price => 'Price too high',
            self::Competitor => 'Chose a competitor',
            self::NoBudget => 'No budget',
            self::NoResponse => 'Stopped responding',
            self::NotAFit => 'Not a fit',
            self::Timing => 'Bad timing',
            self::Other => 'Other',
        };
    }
}
