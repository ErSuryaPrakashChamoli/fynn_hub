<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where an ad account's figures come from.
 */
enum AdDataSource: string implements HasLabel
{
    case Import = 'import';
    case MetaApi = 'meta_api';

    public function getLabel(): string
    {
        return match ($this) {
            self::Import => 'Spreadsheet imports',
            self::MetaApi => 'Meta Marketing API',
        };
    }
}
