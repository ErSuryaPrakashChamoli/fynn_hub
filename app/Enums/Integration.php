<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum Integration: string implements HasLabel
{
    case Lms = 'lms';
    case Website = 'website';
    case Meta = 'meta';
    case Queue = 'queue';

    public function getLabel(): string
    {
        return match ($this) {
            self::Lms => 'FYNN-ON LMS',
            self::Website => 'FynnEdge website',
            self::Meta => 'Meta Lead Ads',
            self::Queue => 'Background jobs',
        };
    }
}
