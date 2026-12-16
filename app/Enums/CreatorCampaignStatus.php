<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A creator campaign from planning to its end. Completed and cancelled
 * campaigns keep their creators, content and results.
 */
enum CreatorCampaignStatus: string implements HasColor, HasLabel
{
    case Planning = 'planning';
    case Live = 'live';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Planning => 'gray',
            self::Live => 'info',
            self::Completed => 'success',
            self::Cancelled => 'danger',
        };
    }

    /**
     * @return list<self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Planning => [self::Live, self::Cancelled],
            self::Live => [self::Completed, self::Cancelled, self::Planning],
            self::Completed => [self::Live],
            self::Cancelled => [self::Planning],
        };
    }

    public function canMoveTo(self $status): bool
    {
        return in_array($status, $this->nextStatuses(), true);
    }

    /**
     * Whether creators and their content can still be added or changed.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Planning, self::Live], true);
    }
}
