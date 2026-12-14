<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * On what basis the asset may be used.
 */
enum AssetRights: string implements HasLabel
{
    case Owned = 'owned';
    case ClientSupplied = 'client_supplied';
    case Licensed = 'licensed';
    case Stock = 'stock';
    case CreatorContent = 'creator_content';

    public function getLabel(): string
    {
        return match ($this) {
            self::Owned => 'Created by us',
            self::ClientSupplied => 'Supplied by the client',
            self::Licensed => 'Licensed',
            self::Stock => 'Stock library',
            self::CreatorContent => 'Creator / user content',
        };
    }
}
