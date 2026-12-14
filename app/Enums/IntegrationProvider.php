<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum IntegrationProvider: string implements HasLabel
{
    case FynnOn = 'fynn_on';
    case Simulated = 'simulated';
    case FynnEdgeWebsite = 'fynnedge_website';

    public function getLabel(): string
    {
        return match ($this) {
            self::FynnOn => 'FYNN-ON LMS (FynnEdge LMS API v1)',
            self::Simulated => 'Simulated LMS (testing only)',
            self::FynnEdgeWebsite => 'FynnEdge website (FynnOn module)',
        };
    }

    /**
     * A simulated provider is never used in production.
     */
    public function isSimulated(): bool
    {
        return $this === self::Simulated;
    }
}
