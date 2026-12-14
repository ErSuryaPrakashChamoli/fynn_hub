<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum DeliveryTarget: string implements HasLabel
{
    case Lms = 'lms';
    case Website = 'website';

    public function getLabel(): string
    {
        return match ($this) {
            self::Lms => 'FYNN-ON LMS',
            self::Website => 'Website status push',
        };
    }

    public function queue(): string
    {
        return match ($this) {
            self::Lms => 'lms-outbound',
            self::Website => 'website-outbound',
        };
    }
}
