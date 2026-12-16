<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A creator's place in a campaign: considered, in talks, signed, done, or
 * dropped. Only signed and completed collaborations count as cost.
 */
enum CreatorCollaborationStatus: string implements HasColor, HasLabel
{
    case Shortlisted = 'shortlisted';
    case Negotiating = 'negotiating';
    case Contracted = 'contracted';
    case Completed = 'completed';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return ucfirst($this->value);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Shortlisted => 'gray',
            self::Negotiating => 'warning',
            self::Contracted => 'info',
            self::Completed => 'success',
            self::Declined, self::Cancelled => 'danger',
        };
    }

    /**
     * @return list<self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Shortlisted => [self::Negotiating, self::Contracted, self::Declined],
            self::Negotiating => [self::Contracted, self::Declined, self::Shortlisted],
            self::Contracted => [self::Completed, self::Cancelled],
            self::Completed => [self::Contracted],
            self::Declined, self::Cancelled => [self::Shortlisted],
        };
    }

    public function canMoveTo(self $status): bool
    {
        return in_array($status, $this->nextStatuses(), true);
    }

    /**
     * Whether the fee is committed: signed or done.
     */
    public function isCommitted(): bool
    {
        return in_array($this, [self::Contracted, self::Completed], true);
    }
}
