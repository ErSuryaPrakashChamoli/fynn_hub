<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * How a policy routes leads. Direct strategies ask the LMS to assign a
 * chosen employee; pool strategies let eligible employees claim the lead.
 * The LMS confirms every assignment.
 */
enum DistributionStrategy: string implements HasDescription, HasLabel
{
    case LmsDirect = 'lms_direct';
    case Fcfs = 'fcfs';
    case Weighted = 'weighted';
    case OpenPool = 'open_pool';
    case OddHourPool = 'odd_hour_pool';

    /** A person asked the LMS for a specific employee; never part of a policy. */
    case Manual = 'manual';

    public function getLabel(): string
    {
        return match ($this) {
            self::LmsDirect => 'Let the LMS assign',
            self::Fcfs => 'First come, first served',
            self::Weighted => 'Performance-weighted',
            self::OpenPool => 'Open pool',
            self::OddHourPool => 'Odd-hour pool',
            self::Manual => 'Manual request',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::LmsDirect => 'Send the lead unassigned; the LMS applies its own rules.',
            self::Fcfs => 'The eligible employee with free capacity who has waited longest since their last lead.',
            self::Weighted => 'A random draw weighted by each employee\'s performance score, workload and ramp-up.',
            self::OpenPool => 'Publish the lead; the first eligible employee to claim it gets it.',
            self::OddHourPool => 'Outside working hours, publish the lead to a pool until the next working morning.',
            self::Manual => 'A member asked the LMS to assign the lead to a chosen employee.',
        };
    }

    /**
     * Strategies that choose one employee from the LMS's eligible list.
     */
    public function choosesEmployee(): bool
    {
        return in_array($this, [self::Fcfs, self::Weighted], true);
    }

    public function isPool(): bool
    {
        return in_array($this, [self::OpenPool, self::OddHourPool], true);
    }

    /**
     * Strategies a policy may use as its main strategy.
     *
     * @return list<self>
     */
    public static function forPolicies(): array
    {
        return array_values(array_filter(self::cases(), fn (self $strategy): bool => $strategy !== self::Manual));
    }

    /**
     * Strategies a policy may fall back to.
     *
     * @return list<self>
     */
    public static function fallbacks(): array
    {
        return [self::LmsDirect, self::Fcfs, self::Weighted, self::OpenPool];
    }
}
