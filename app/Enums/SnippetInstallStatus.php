<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What a check of a website's page found about the FLI snippet.
 */
enum SnippetInstallStatus: string implements HasColor, HasLabel
{
    case Installed = 'installed';
    case WrongKey = 'wrong_key';
    case Missing = 'missing';
    case Unreachable = 'unreachable';

    public function getLabel(): string
    {
        return match ($this) {
            self::Installed => 'Installed',
            self::WrongKey => 'Another site\'s key',
            self::Missing => 'Not found',
            self::Unreachable => 'Could not check',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Installed => 'success',
            self::WrongKey, self::Missing => 'danger',
            self::Unreachable => 'warning',
        };
    }
}
