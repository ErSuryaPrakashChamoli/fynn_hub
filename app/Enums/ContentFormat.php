<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a content item is produced as.
 */
enum ContentFormat: string implements HasLabel
{
    case Post = 'post';
    case Carousel = 'carousel';
    case Reel = 'reel';
    case Video = 'video';
    case Story = 'story';
    case Article = 'article';
    case AdCreative = 'ad_creative';
    case Email = 'email';
    case Newsletter = 'newsletter';
    case LandingPage = 'landing_page';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Post => 'Image post',
            self::Reel => 'Reel / short video',
            self::Article => 'Blog article',
            self::AdCreative => 'Ad creative',
            self::LandingPage => 'Landing page copy',
            default => $this->name,
        };
    }
}
