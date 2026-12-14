<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Whether the agency has been given access to a client account.
 */
enum AccountAccess: string implements HasColor, HasLabel
{
    case Requested = 'requested';
    case Granted = 'granted';
    case Revoked = 'revoked';
    case NotNeeded = 'not_needed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Requested => 'Access requested',
            self::Granted => 'Access granted',
            self::Revoked => 'Access revoked',
            self::NotNeeded => 'Not needed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Requested => 'warning',
            self::Granted => 'success',
            self::Revoked => 'danger',
            self::NotNeeded => 'gray',
        };
    }
}
