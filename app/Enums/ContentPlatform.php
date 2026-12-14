<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where a content item is meant to appear. Publishing to these channels
 * is handled separately from production.
 */
enum ContentPlatform: string implements HasLabel
{
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case LinkedIn = 'linkedin';
    case X = 'x';
    case YouTube = 'youtube';
    case GoogleBusiness = 'google_business';
    case Website = 'website';
    case Email = 'email';
    case WhatsApp = 'whatsapp';

    public function getLabel(): string
    {
        return match ($this) {
            self::LinkedIn => 'LinkedIn',
            self::X => 'X (Twitter)',
            self::YouTube => 'YouTube',
            self::GoogleBusiness => 'Google Business Profile',
            self::WhatsApp => 'WhatsApp',
            default => $this->name,
        };
    }
}
