<?php

namespace App\Enums;

/**
 * Where FLI can post the approved reply to a review or mention itself:
 * under a Facebook comment (as the Page) or an Instagram comment (as the
 * account). Other items are answered on the platform by hand.
 */
enum ReplyTarget: string
{
    case FacebookComment = 'facebook_comment';
    case InstagramComment = 'instagram_comment';

    public function platformName(): string
    {
        return match ($this) {
            self::FacebookComment => 'Facebook',
            self::InstagramComment => 'Instagram',
        };
    }
}
