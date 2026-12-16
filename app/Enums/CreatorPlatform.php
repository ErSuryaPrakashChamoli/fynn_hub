<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where a creator publishes. Wider than the platforms FynnHub publishes to
 * itself, since creators also write blogs and host podcasts.
 */
enum CreatorPlatform: string implements HasLabel
{
    case Instagram = 'instagram';
    case YouTube = 'youtube';
    case Facebook = 'facebook';
    case LinkedIn = 'linkedin';
    case X = 'x';
    case Blog = 'blog';
    case Podcast = 'podcast';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Instagram => 'Instagram',
            self::YouTube => 'YouTube',
            self::Facebook => 'Facebook',
            self::LinkedIn => 'LinkedIn',
            self::X => 'X',
            self::Blog => 'Blog',
            self::Podcast => 'Podcast',
            self::Other => 'Other',
        };
    }
}
