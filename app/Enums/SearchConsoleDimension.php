<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a Search Console row counts: a search query or a page of the site.
 */
enum SearchConsoleDimension: string implements HasLabel
{
    case Query = 'query';
    case Page = 'page';

    public function getLabel(): string
    {
        return match ($this) {
            self::Query => 'Search query',
            self::Page => 'Page',
        };
    }
}
