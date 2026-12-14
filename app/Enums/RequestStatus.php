<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum RequestStatus: string implements HasColor, HasLabel
{
    case Open = 'open';
    case InProgress = 'in_progress';
    case WaitingOnClient = 'waiting_on_client';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function getLabel(): string
    {
        return match ($this) {
            self::InProgress => 'In progress',
            self::WaitingOnClient => 'Waiting on client',
            default => $this->name,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'warning',
            self::InProgress => 'info',
            self::WaitingOnClient => 'gray',
            self::Resolved, self::Closed => 'success',
        };
    }

    public function isOpen(): bool
    {
        return in_array($this, [self::Open, self::InProgress, self::WaitingOnClient], true);
    }

    /**
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Open, self::InProgress, self::WaitingOnClient];
    }
}
