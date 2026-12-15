<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a marketing or service message reaches a person.
 */
enum MessageChannel: string implements HasLabel
{
    case Email = 'email';
    case Sms = 'sms';
    case WhatsApp = 'whatsapp';

    public function getLabel(): string
    {
        return match ($this) {
            self::Email => 'Email',
            self::Sms => 'SMS',
            self::WhatsApp => 'WhatsApp',
        };
    }

    /**
     * The consent channel a person's answer is recorded on.
     */
    public function consentChannel(): ConsentChannel
    {
        return match ($this) {
            self::Email => ConsentChannel::Email,
            self::Sms => ConsentChannel::Sms,
            self::WhatsApp => ConsentChannel::WhatsApp,
        };
    }

    /**
     * Phone channels may only send in the daytime (TRAI rules for
     * promotional messages in India).
     */
    public function hasQuietHours(): bool
    {
        return $this !== self::Email;
    }
}
