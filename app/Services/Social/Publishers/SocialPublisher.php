<?php

namespace App\Services\Social\Publishers;

use App\Models\AssetVersion;
use App\Models\Publication;
use App\Models\SocialAccount;

/**
 * Posts to a platform through its API.
 */
interface SocialPublisher
{
    /**
     * @param  list<AssetVersion>  $media  Clean files to attach, in order.
     */
    public function publish(Publication $publication, SocialAccount $account, array $media): PublishResult;

    /**
     * Lifetime figures of a published post (reach, views, likes, comments,
     * shares, saves, clicks: whichever the platform gives), or null when
     * unavailable.
     *
     * @return array<string, int>|null
     */
    public function insights(SocialAccount $account, string $externalId): ?array;

    /**
     * The account's follower count, or null when unavailable.
     */
    public function followers(SocialAccount $account): ?int;
}
