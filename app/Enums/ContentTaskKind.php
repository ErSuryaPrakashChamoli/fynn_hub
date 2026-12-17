<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The production work a content item needs, each done by its own person.
 */
enum ContentTaskKind: string implements HasLabel
{
    case Caption = 'caption';
    case Script = 'script';
    case Design = 'design';
    case VideoEdit = 'video_edit';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::VideoEdit => 'Video edit',
            default => $this->name,
        };
    }
}
