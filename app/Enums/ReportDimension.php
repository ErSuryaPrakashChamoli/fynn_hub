<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a custom report groups leads by. Times are the day, week or month
 * FynnHub received the lead in the organization's timezone; the employee
 * and team are those the LMS has the lead with now.
 */
enum ReportDimension: string implements HasLabel
{
    case Source = 'source';
    case Product = 'product';
    case Platform = 'platform';
    case Client = 'client';
    case Employee = 'employee';
    case Team = 'team';
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';

    public function getLabel(): string
    {
        return match ($this) {
            self::Source => 'Source',
            self::Product => 'Loan product',
            self::Platform => 'Platform',
            self::Client => 'Client or brand',
            self::Employee => 'Employee (LMS)',
            self::Team => 'Team (LMS)',
            self::Day => 'Day received',
            self::Week => 'Week received',
            self::Month => 'Month received',
        };
    }

    public function isTime(): bool
    {
        return in_array($this, [self::Day, self::Week, self::Month], true);
    }
}
