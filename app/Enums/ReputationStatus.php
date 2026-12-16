<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where the response to a review or mention stands: a reply is drafted,
 * approved, then posted on the platform by hand and recorded; or no reply
 * is needed.
 */
enum ReputationStatus: string implements HasColor, HasLabel
{
    case New = 'new';
    case Drafted = 'drafted';
    case Approved = 'approved';
    case Responded = 'responded';
    case NotNeeded = 'not_needed';

    public function getLabel(): string
    {
        return match ($this) {
            self::New => 'Needs response',
            self::Drafted => 'Reply drafted',
            self::Approved => 'Reply approved',
            self::Responded => 'Responded',
            self::NotNeeded => 'No response needed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New => 'warning',
            self::Drafted => 'info',
            self::Approved => 'primary',
            self::Responded => 'success',
            self::NotNeeded => 'gray',
        };
    }

    /**
     * Whether a response is still to be given.
     */
    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::New, self::Drafted, self::Approved];
    }
}
