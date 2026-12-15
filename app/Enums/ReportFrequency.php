<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How often a scheduled report is sent, and so the period it covers: the
 * day, the seven days or the calendar month before it is sent.
 */
enum ReportFrequency: string implements HasLabel
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function getLabel(): string
    {
        return match ($this) {
            self::Daily => 'Every day, covering the day before',
            self::Weekly => 'Every week, covering the 7 days before',
            self::Monthly => 'Every month (on the 1st), covering the month before',
        };
    }
}
