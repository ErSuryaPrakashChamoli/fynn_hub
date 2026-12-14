<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where one scheduled post is: scheduled → publishing → published. Posts
 * made by hand, and automatic posts whose outcome the platform did not
 * confirm, wait for a person to confirm them with the link.
 */
enum PublicationStatus: string implements HasColor, HasLabel
{
    case Scheduled = 'scheduled';
    case Publishing = 'publishing';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case Published = 'published';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return $this === self::AwaitingConfirmation ? 'Awaiting confirmation' : $this->name;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Scheduled => 'info',
            self::Publishing, self::AwaitingConfirmation => 'warning',
            self::Published => 'success',
            self::Failed => 'danger',
            self::Cancelled => 'gray',
        };
    }

    /**
     * Statuses that still hold a slot for the same content on the same
     * account.
     *
     * @return list<self>
     */
    public static function live(): array
    {
        return [self::Scheduled, self::Publishing, self::AwaitingConfirmation, self::Published];
    }
}
