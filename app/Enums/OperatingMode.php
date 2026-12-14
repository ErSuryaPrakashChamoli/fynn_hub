<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * How an organization uses FLI. Both modes run on the same platform; the
 * mode changes labels (clients vs brands) and which features apply.
 */
enum OperatingMode: string implements HasDescription, HasLabel
{
    case Agency = 'agency';
    case Business = 'business';

    public function getLabel(): string
    {
        return match ($this) {
            self::Agency => 'Agency',
            self::Business => 'Direct business',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Agency => 'Manages marketing for several clients, each in its own workspace.',
            self::Business => 'Manages its own marketing, optionally across brands or departments.',
        };
    }

    /**
     * What a workspace is called in this mode.
     */
    public function workspaceLabel(): string
    {
        return match ($this) {
            self::Agency => 'Client',
            self::Business => 'Brand',
        };
    }
}
