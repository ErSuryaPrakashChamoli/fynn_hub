<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What the organization spent money on.
 */
enum ExpenseCategory: string implements HasLabel
{
    case Media = 'media';
    case Software = 'software';
    case Freelancers = 'freelancers';
    case Production = 'production';
    case StockMedia = 'stock_media';
    case Hosting = 'hosting';
    case Travel = 'travel';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Media => 'Advertising and media bought',
            self::Software => 'Software and subscriptions',
            self::Freelancers => 'Freelancers and contractors',
            self::Production => 'Production (shoots, printing)',
            self::StockMedia => 'Stock photos, music and fonts',
            self::Hosting => 'Hosting and domains',
            self::Travel => 'Travel',
            self::Other => 'Other',
        };
    }
}
