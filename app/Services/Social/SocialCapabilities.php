<?php

namespace App\Services\Social;

use App\Enums\PublisherKind;
use App\Enums\SocialPlatform;
use App\Models\AssetVersion;
use App\Models\SocialAccount;

/**
 * What each account can do: the platform's limits (caption length, media
 * rules, video length, daily posts) and which posts its publisher can make
 * automatically. Anything else is still possible by hand.
 */
class SocialCapabilities
{
    /**
     * @return array{caption_limit: int, requires_media: bool, requires_video: bool, max_images: int, max_video_seconds: int, daily_limit: ?int, title_limit: ?int, requires_title: bool, max_hashtags: ?int, supports_cover: bool, automatic: list<string>, unsupported: list<string>}
     */
    public function for(SocialAccount $account): array
    {
        $limits = $account->platform->limits();
        $automatic = match (true) {
            $account->publisher === PublisherKind::MetaGraph && $account->platform === SocialPlatform::Facebook => ['text', 'link', 'single_image'],
            $account->publisher === PublisherKind::MetaGraph && $account->platform === SocialPlatform::Instagram => ['single_image'],
            $account->publisher === PublisherKind::GoogleBusinessProfile && $account->platform === SocialPlatform::GoogleBusiness => ['text', 'link', 'single_image'],
            default => [],
        };

        return [
            ...$limits,
            'daily_limit' => $account->daily_limit ?? $limits['daily_limit'],
            'automatic' => $automatic,
            'unsupported' => match ($account->publisher) {
                PublisherKind::MetaGraph => ['video', 'multiple_images', 'stories'],
                PublisherKind::GoogleBusinessProfile => ['video', 'multiple_images'],
                default => [],
            },
        ];
    }

    /**
     * What is wrong with a post for this account, in words: its text
     * (hashtags included), files, title and cover.
     *
     * @param  list<AssetVersion>  $media
     * @return list<string>
     */
    public function problems(SocialAccount $account, string $text, array $media, ?string $title = null, ?AssetVersion $cover = null): array
    {
        $limits = $this->for($account);
        $images = array_values(array_filter($media, fn (AssetVersion $version): bool => str_starts_with((string) $version->mime_type, 'image/')));
        $videos = array_values(array_filter($media, fn (AssetVersion $version): bool => $version->isVideo()));
        $problems = [];
        $label = $account->platform->getLabel();

        if (mb_strlen($text) > $limits['caption_limit']) {
            $problems[] = "{$label} allows {$limits['caption_limit']} characters; this text has ".mb_strlen($text).'.';
        }

        if ($limits['requires_media'] && $media === []) {
            $problems[] = "{$label} needs an image or a video.";
        }

        if ($limits['requires_video'] && $videos === []) {
            $problems[] = "{$label} needs a video.";
        }

        if (count($images) > $limits['max_images']) {
            $problems[] = "{$label} takes at most {$limits['max_images']} images.";
        }

        foreach ($videos as $video) {
            if ($video->duration_ms !== null && $video->duration_ms > $limits['max_video_seconds'] * 1000) {
                $problems[] = "\"{$video->original_name}\" is longer than the {$limits['max_video_seconds']} seconds {$label} allows.";
            }
        }

        $hashtags = self::countHashtags($text);

        if ($limits['max_hashtags'] !== null && $hashtags > $limits['max_hashtags']) {
            $problems[] = "{$label} allows {$limits['max_hashtags']} ".($limits['max_hashtags'] === 1 ? 'hashtag' : 'hashtags')."; this post has {$hashtags}.";
        }

        $problems = [...$problems, ...$this->titleProblems($limits, $label, $title)];

        if ($cover !== null) {
            $problems[] = match (true) {
                ! $limits['supports_cover'] => "{$label} takes no cover image.",
                ! str_starts_with((string) $cover->mime_type, 'image/') => 'The cover must be an image.',
                $videos === [] => 'A cover goes with a video.',
                default => null,
            };
        }

        return array_values(array_filter($problems));
    }

    /**
     * Hashtags in the text, as platforms count them.
     */
    public static function countHashtags(string $text): int
    {
        return (int) preg_match_all('/(?<![\p{L}\p{N}_&#])#[\p{L}\p{N}_]+/u', $text);
    }

    /**
     * @param  array{title_limit: ?int, requires_title: bool}  $limits
     * @return list<string>
     */
    private function titleProblems(array $limits, string $label, ?string $title): array
    {
        $length = mb_strlen((string) $title);

        return match (true) {
            $limits['title_limit'] === null && $length > 0 => ["{$label} posts have no title."],
            $limits['requires_title'] && $length === 0 => ["{$label} needs a title."],
            $limits['title_limit'] !== null && $length > $limits['title_limit'] => ["{$label} titles take at most {$limits['title_limit']} characters; this one has {$length}."],
            default => [],
        };
    }

    /**
     * Whether the account's publisher can post this automatically.
     *
     * @param  list<AssetVersion>  $media
     */
    public function canAutomate(SocialAccount $account, string $text, ?string $link, array $media): bool
    {
        $automatic = $this->for($account)['automatic'];
        $videos = array_filter($media, fn (AssetVersion $version): bool => ! str_starts_with((string) $version->mime_type, 'image/'));

        return match (true) {
            $automatic === [], $videos !== [], count($media) > 1 => false,
            count($media) === 1 => in_array('single_image', $automatic, true),
            filled($link) => in_array('link', $automatic, true),
            default => in_array('text', $automatic, true),
        };
    }
}
