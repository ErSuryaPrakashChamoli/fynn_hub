<?php

namespace App\Services\Reputation;

use Carbon\CarbonImmutable;

/**
 * A social-listening service that finds posts, comments and articles
 * containing terms (hashtags, handles, words). FLI asks it only for the
 * terms a client tracks, and only for clients with an active listening
 * source. None is configured until the owner chooses a provider (O-11).
 */
interface ListeningProvider
{
    /**
     * Mentions published at or after the time given that contain any of
     * the terms. Throws when the provider cannot be reached or refuses.
     *
     * @param  list<string>  $terms
     * @return iterable<ListeningMention>
     */
    public function mentions(array $terms, CarbonImmutable $since): iterable;
}
