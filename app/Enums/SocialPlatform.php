<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A social platform content is published to. Values match the content
 * platforms, so a content item's targets map onto accounts. Each
 * platform's limits come from configuration (fynnhub.social.platforms).
 */
enum SocialPlatform: string implements HasLabel
{
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case LinkedIn = 'linkedin';
    case X = 'x';
    case YouTube = 'youtube';
    case GoogleBusiness = 'google_business';

    public function getLabel(): string
    {
        return ContentPlatform::from($this->value)->getLabel();
    }

    /**
     * @return array{caption_limit: int, requires_media: bool, requires_video: bool, max_images: int, max_video_seconds: int, daily_limit: ?int}
     */
    public function limits(): array
    {
        return [
            'caption_limit' => 2200,
            'requires_media' => false,
            'requires_video' => false,
            'max_images' => 1,
            'max_video_seconds' => 60,
            'daily_limit' => null,
            ...(array) config('fynnhub.social.platforms.'.$this->value, []),
        ];
    }

    /**
     * Whether the Meta Graph API can publish to this platform.
     */
    public function isMeta(): bool
    {
        return in_array($this, [self::Facebook, self::Instagram], true);
    }
}
