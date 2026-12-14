<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Forward-only progress of a lead inside FYNN-ON, mirrored from LMS events.
 */
enum LmsMilestone: string implements HasColor, HasLabel
{
    case LmsAccepted = 'lms_accepted';
    case Assigned = 'assigned';
    case Contacted = 'contacted';
    case Qualified = 'qualified';
    case Application = 'application';
    case InProcess = 'in_process';
    case Approved = 'approved';
    case Disbursed = 'disbursed';

    public function rank(): int
    {
        return array_search($this, self::cases(), true) + 1;
    }

    public function isAfter(?self $other): bool
    {
        return $other === null || $this->rank() > $other->rank();
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::LmsAccepted => 'Accepted by LMS',
            self::InProcess => 'In process',
            default => str($this->name)->headline()->toString(),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Approved, self::Disbursed => 'success',
            self::LmsAccepted, self::Assigned => 'info',
            default => 'primary',
        };
    }
}
