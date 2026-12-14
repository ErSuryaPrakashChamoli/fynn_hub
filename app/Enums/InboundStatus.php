<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum InboundStatus: string implements HasColor, HasLabel
{
    case Received = 'received';
    case Processing = 'processing';
    case Processed = 'processed';
    case Held = 'held';
    case Rejected = 'rejected';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return str($this->name)->headline()->toString();
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Processed => 'success',
            self::Received, self::Processing => 'info',
            self::Held => 'warning',
            self::Rejected, self::Failed => 'danger',
        };
    }
}
