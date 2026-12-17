<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * The decision on a creator's draft: waiting, approved, or sent back with
 * the changes wanted.
 */
enum CreatorDraftReview: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Approved = 'approved';
    case ChangesRequested = 'changes_requested';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Waiting for review',
            self::Approved => 'Approved',
            self::ChangesRequested => 'Changes requested',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::Approved => 'success',
            self::ChangesRequested => 'danger',
        };
    }
}
