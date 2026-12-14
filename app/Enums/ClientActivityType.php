<?php

namespace App\Enums;

use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;
use Filament\Support\Icons\Heroicon;

enum ClientActivityType: string implements HasIcon, HasLabel
{
    case Note = 'note';
    case Call = 'call';
    case Meeting = 'meeting';
    case Email = 'email';
    case Message = 'message';

    public function getLabel(): string
    {
        return $this->name;
    }

    public function getIcon(): Heroicon
    {
        return match ($this) {
            self::Note => Heroicon::OutlinedPencilSquare,
            self::Call => Heroicon::OutlinedPhone,
            self::Meeting => Heroicon::OutlinedUserGroup,
            self::Email => Heroicon::OutlinedEnvelope,
            self::Message => Heroicon::OutlinedChatBubbleLeftRight,
        };
    }
}
