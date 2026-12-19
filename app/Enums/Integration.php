<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum Integration: string implements HasLabel
{
    case Lms = 'lms';
    case Website = 'website';
    case Meta = 'meta';
    case Google = 'google';
    case LinkedIn = 'linkedin';
    case Microsoft = 'microsoft';
    case SeoData = 'seo_data';
    case Payments = 'payments';
    case Queue = 'queue';

    public function getLabel(): string
    {
        return match ($this) {
            self::Lms => 'LMS / CRM',
            self::Website => 'Website',
            self::Meta => 'Meta Lead Ads',
            self::Google => 'Google',
            self::LinkedIn => 'LinkedIn',
            self::Microsoft => 'Microsoft Advertising',
            self::SeoData => 'SEO data provider',
            self::Payments => 'Payment provider',
            self::Queue => 'Background jobs',
        };
    }
}
