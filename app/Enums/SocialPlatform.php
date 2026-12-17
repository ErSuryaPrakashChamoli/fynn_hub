<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * A social platform content is published to. Values match the content
 * platforms, so a content item's targets map onto accounts. Each
 * platform's limits come from configuration (fynnhub.social.platforms).
 * TikTok, Threads and Pinterest are posted by hand until their APIs are
 * approved for the agency.
 */
enum SocialPlatform: string implements HasLabel
{
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case LinkedIn = 'linkedin';
    case X = 'x';
    case YouTube = 'youtube';
    case GoogleBusiness = 'google_business';
    case TikTok = 'tiktok';
    case Threads = 'threads';
    case Pinterest = 'pinterest';

    public function getLabel(): string
    {
        return ContentPlatform::from($this->value)->getLabel();
    }

    /**
     * `title_limit` is null where posts have no title; `max_hashtags` null
     * where the platform sets no limit.
     *
     * @return array{caption_limit: int, requires_media: bool, requires_video: bool, max_images: int, max_video_seconds: int, daily_limit: ?int, title_limit: ?int, requires_title: bool, max_hashtags: ?int, supports_cover: bool}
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
            'title_limit' => null,
            'requires_title' => false,
            'max_hashtags' => null,
            'supports_cover' => false,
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
