<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The DLT category a sender header and its templates are registered in.
 * A template is registered under a header of its own category, so the
 * header decides what may be sent through it.
 */
enum SmsCategory: string implements HasLabel
{
    case Promotional = 'promotional';
    case Service = 'service';
    case Transactional = 'transactional';

    public function getLabel(): string
    {
        return match ($this) {
            self::Promotional => 'Promotional',
            self::Service => 'Service',
            self::Transactional => 'Transactional',
        };
    }

    /**
     * Marketing goes only through promotional headers; messages about the
     * person's own enquiry through service or transactional ones.
     */
    public function fits(MessagePurpose $purpose): bool
    {
        return ($this === self::Promotional) === ($purpose === MessagePurpose::Marketing);
    }
}
