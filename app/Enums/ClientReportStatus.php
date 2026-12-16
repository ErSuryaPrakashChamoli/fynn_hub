<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Whether the client can see a monthly report yet.
 */
enum ClientReportStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Published = 'published';

    public function getLabel(): string
    {
        return $this->name;
    }

    public function getColor(): string
    {
        return $this === self::Published ? 'success' : 'gray';
    }
}
