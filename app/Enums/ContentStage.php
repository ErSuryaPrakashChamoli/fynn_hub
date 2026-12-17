<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a content item is in production: idea → briefed → in production
 * → internal review → client review → approved. Either review can send
 * it back with changes requested; a resubmission starts a new version.
 * Archived items are kept but leave the calendar.
 */
enum ContentStage: string implements HasColor, HasLabel
{
    case Idea = 'idea';
    case Briefed = 'briefed';
    case InProduction = 'in_production';
    case InternalReview = 'internal_review';
    case ClientReview = 'client_review';
    case ChangesRequested = 'changes_requested';
    case Approved = 'approved';
    case Archived = 'archived';

    public function getLabel(): string
    {
        return match ($this) {
            self::InProduction => 'In production',
            self::InternalReview => 'Internal review',
            self::ClientReview => 'Client review',
            self::ChangesRequested => 'Changes requested',
            default => $this->name,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Idea, self::Archived => 'gray',
            self::Briefed, self::InProduction => 'info',
            self::InternalReview, self::ClientReview => 'warning',
            self::ChangesRequested => 'danger',
            self::Approved => 'success',
        };
    }

    /**
     * Stages a client user may see: the work put in front of them and the
     * work they approved.
     *
     * @return list<self>
     */
    public static function clientVisible(): array
    {
        return [self::ClientReview, self::Approved];
    }

    public function isClientVisible(): bool
    {
        return in_array($this, self::clientVisible(), true);
    }

    /**
     * Stages in which production tasks can be added and moved: before the
     * first submission, and when the content is back for changes.
     */
    public function acceptsProductionWork(): bool
    {
        return in_array($this, [self::Idea, self::Briefed, self::InProduction, self::ChangesRequested], true);
    }

    /**
     * Stages in which the draft can be submitted for review.
     */
    public function canSubmit(): bool
    {
        return in_array($this, [self::InProduction, self::ChangesRequested], true);
    }

    /**
     * @return list<self>
     */
    public static function active(): array
    {
        return [self::Idea, self::Briefed, self::InProduction, self::InternalReview, self::ClientReview, self::ChangesRequested];
    }
}
