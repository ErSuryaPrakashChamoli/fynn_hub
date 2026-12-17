<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How often a site is audited without being asked.
 */
enum SeoAuditFrequency: string implements HasLabel
{
    case Manual = 'manual';
    case Weekly = 'weekly';
    case Monthly = 'monthly';

    public function getLabel(): string
    {
        return match ($this) {
            self::Manual => 'Only when asked',
            self::Weekly => 'Every week',
            self::Monthly => 'Every month',
        };
    }

    /**
     * Days between audits, or null when audits run only when asked.
     */
    public function days(): ?int
    {
        return match ($this) {
            self::Manual => null,
            self::Weekly => 7,
            self::Monthly => 30,
        };
    }
}
