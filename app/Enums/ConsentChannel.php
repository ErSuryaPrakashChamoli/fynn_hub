<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The channel a consent covers. `Any` covers every channel; a record for a
 * single channel is more specific only when it is also more recent.
 */
enum ConsentChannel: string implements HasLabel
{
    case Any = 'any';
    case Call = 'call';
    case Sms = 'sms';
    case WhatsApp = 'whatsapp';
    case Email = 'email';

    public function getLabel(): string
    {
        return match ($this) {
            self::Any => 'All channels',
            self::Sms => 'SMS',
            self::WhatsApp => 'WhatsApp',
            default => $this->name,
        };
    }
}
