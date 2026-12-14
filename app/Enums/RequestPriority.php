<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A client request's priority. Each priority has a resolution target in
 * hours (config fynnhub.clients.request_targets_hours) that sets the due time.
 */
enum RequestPriority: string implements HasColor, HasLabel
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';

    public function getLabel(): string
    {
        return $this->name;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Low => 'gray',
            self::Normal => 'info',
            self::High => 'warning',
            self::Urgent => 'danger',
        };
    }

    public function targetHours(): int
    {
        return (int) config("fynnhub.clients.request_targets_hours.{$this->value}", 72);
    }
}
