<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum ClientDocumentStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Signed = 'signed';
    case Declined = 'declined';
    case Expired = 'expired';
    case Superseded = 'superseded';

    public function getLabel(): string
    {
        return match ($this) {
            self::Signed => 'Signed / accepted',
            default => $this->name,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft, self::Superseded => 'gray',
            self::Sent => 'info',
            self::Signed => 'success',
            self::Declined, self::Expired => 'danger',
        };
    }
}
