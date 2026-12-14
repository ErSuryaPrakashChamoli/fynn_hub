<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum WorkspaceAccess: string implements HasLabel
{
    case All = 'all';
    case Selected = 'selected';

    public function getLabel(): string
    {
        return match ($this) {
            self::All => 'All workspaces',
            self::Selected => 'Selected workspaces only',
        };
    }
}
