<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum RequestCategory: string implements HasLabel
{
    case ChangeRequest = 'change_request';
    case NewRequirement = 'new_requirement';
    case Issue = 'issue';
    case Question = 'question';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::ChangeRequest => 'Change to existing work',
            self::NewRequirement => 'New requirement',
            self::Issue => 'Problem or complaint',
            self::Question => 'Question',
            self::Other => 'Other',
        };
    }
}
