<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A piece of content a creator owes: planned, sent in as a draft for
 * approval, approved, then published (with its link) or missed.
 */
enum CreatorDeliverableStatus: string implements HasColor, HasLabel
{
    case Planned = 'planned';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Published = 'published';
    case Missed = 'missed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Submitted => 'Draft submitted',
            default => ucfirst($this->value),
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Planned => 'gray',
            self::Submitted => 'warning',
            self::Approved => 'info',
            self::Published => 'success',
            self::Missed => 'danger',
        };
    }

    /**
     * Where content can go next. Publishing has its own action, since it
     * needs the link; a published piece stays published.
     *
     * @return list<self>
     */
    public function nextStatuses(): array
    {
        return match ($this) {
            self::Planned => [self::Submitted, self::Missed],
            self::Submitted => [self::Approved, self::Planned, self::Missed],
            self::Approved => [self::Submitted, self::Missed],
            self::Published => [],
            self::Missed => [self::Planned],
        };
    }

    /**
     * Moves a member makes by hand: a draft submitted and approved come
     * from the creator's drafts and their review.
     *
     * @return list<self>
     */
    public function manualNextStatuses(): array
    {
        return array_values(array_filter($this->nextStatuses(), fn (self $status): bool => ! in_array($status, [self::Submitted, self::Approved], true)));
    }

    public function canMoveTo(self $status): bool
    {
        return in_array($status, $this->nextStatuses(), true);
    }
}
