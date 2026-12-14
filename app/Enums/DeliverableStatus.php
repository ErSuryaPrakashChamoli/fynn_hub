<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a deliverable is: planned → assigned → in progress → completed
 * (awaiting approval) → approved → published. A revision sends completed
 * or approved work back to in progress. Overdue and remaining are derived.
 */
enum DeliverableStatus: string implements HasColor, HasLabel
{
    case Planned = 'planned';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Approved = 'approved';
    case Published = 'published';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::InProgress => 'In progress',
            self::Completed => 'Awaiting approval',
            default => $this->name,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Planned, self::Cancelled => 'gray',
            self::Assigned, self::InProgress => 'info',
            self::Completed => 'warning',
            self::Approved, self::Published => 'success',
        };
    }

    /**
     * Approved or published: the commitment is met.
     */
    public function isDelivered(): bool
    {
        return in_array($this, [self::Approved, self::Published], true);
    }

    /**
     * Still owed: not delivered and not cancelled.
     */
    public function isOutstanding(): bool
    {
        return ! $this->isDelivered() && $this !== self::Cancelled;
    }

    /**
     * @return list<self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Planned => [self::Assigned, self::InProgress, self::Cancelled],
            self::Assigned => [self::Planned, self::InProgress, self::Cancelled],
            self::InProgress => [self::Completed, self::Cancelled],
            self::Completed => [self::Approved, self::InProgress],
            self::Approved => [self::Published, self::InProgress],
            self::Published => [],
            self::Cancelled => [self::Planned],
        };
    }

    public function canMoveTo(self $status): bool
    {
        return in_array($status, $this->nextStatuses(), true);
    }

    /**
     * @return list<self>
     */
    public static function outstanding(): array
    {
        return [self::Planned, self::Assigned, self::InProgress, self::Completed];
    }
}
