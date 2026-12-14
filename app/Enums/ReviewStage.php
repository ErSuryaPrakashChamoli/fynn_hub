<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Who reviewed a content version: the agency's own reviewer or the client.
 */
enum ReviewStage: string implements HasLabel
{
    case Internal = 'internal';
    case Client = 'client';

    public function getLabel(): string
    {
        return $this->name;
    }
}
