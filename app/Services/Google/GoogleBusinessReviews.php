<?php

namespace App\Services\Google;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Enums\ReputationPlatform;
use App\Enums\ReputationStatus;
use App\Jobs\ImportGoogleReviews;
use App\Models\GoogleConnection;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Services\Monitoring\AlertManager;
use App\Services\Reputation\Reputation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * A Google review source read from its Business Profile location with a
 * connected Google account (Business Profile API v4.9 reviews methods):
 * new reviews are recorded, reviews changed on Google are updated, and a
 * reply someone posted on Google counts as the response. An approved reply
 * can be posted to Google from FLI.
 *
 * The first import reads the reviews changed in the last
 * `fynnhub.google.business_review_days` days; each later one reads back
 * to a day before the previous import, or further, to the oldest review
 * still waiting for a response, so a reply posted to it on Google is
 * found (Google orders reviews by when the review changed, not its reply).
 */
class GoogleBusinessReviews
{
    /**
     * Most pages of 50 reviews read in one import.
     */
    private const int MaxPages = 20;

    /**
     * Google's limit on a reply, in bytes.
     */
    public const int ReplyMaxBytes = 4096;

    private const array Stars = ['ONE' => 1, 'TWO' => 2, 'THREE' => 3, 'FOUR' => 4, 'FIVE' => 5];

    public function __construct(
        private GoogleApi $api,
        private GoogleBusinessProfile $profile,
        private Reputation $reputation,
        private AlertManager $alerts,
    ) {}

    /**
     * Reads the source's reviews from a Business Profile location from now
     * on, after checking that the account can read them, and imports them.
     *
     * @throws ValidationException
     */
    public function connect(ReputationSource $source, ?int $googleConnectionId, ?string $location): ReputationSource
    {
        $connection = $googleConnectionId === null ? null : GoogleConnection::query()->find($googleConnectionId);
        $location = trim((string) $location);

        if ($source->platform !== ReputationPlatform::Google) {
            throw ValidationException::withMessages(['gbp_location' => 'Only a Google Business Profile source can read its reviews from Google.']);
        }

        if (! $source->is_active) {
            throw ValidationException::withMessages(['gbp_location' => 'This source is switched off.']);
        }

        $problems = array_filter([
            'google_connection_id' => match (true) {
                $connection === null => 'Choose a Google account connected under Integrations → Google accounts.',
                ! $connection->isUsable(GoogleConnection::BusinessProfileScope) => $connection->label().' cannot be used for Google Business Profile: connect it again under Integrations → Google accounts with that box ticked, or choose another.',
                default => null,
            },
            'gbp_location' => GoogleBusinessProfile::isLocation($location) ? null : 'Choose the location from the list, or enter it as accounts/…/locations/… .',
        ]);

        if ($problems !== []) {
            throw ValidationException::withMessages($problems);
        }

        $problem = $this->profile->check($connection, $location);

        if ($problem !== null) {
            throw ValidationException::withMessages(['gbp_location' => $problem]);
        }

        $source->forceFill([
            'google_connection_id' => $connection->getKey(),
            'gbp_location' => $location,
            'gbp_location_title' => Str::limit((string) ($this->profile->cachedLocations($connection)['locations'][$location] ?? ''), 150, '') ?: null,
            'gbp_imported_at' => $source->gbp_location === $location ? $source->gbp_imported_at : null,
            'gbp_last_error' => null,
        ])->save();

        ImportGoogleReviews::dispatch($source->getKey())->afterCommit();

        return $source;
    }

    /**
     * Stops reading the source's reviews from Google; reviews already
     * imported stay.
     */
    public function disconnect(ReputationSource $source): void
    {
        $source->forceFill(['google_connection_id' => null, 'gbp_location' => null, 'gbp_location_title' => null, 'gbp_last_error' => null])->save();
        $this->alerts->resolve($this->alertKey($source), 'Reviews are no longer read from Google for this source.');
    }

    /**
     * Imports the reviews changed since the last import. Returns how many
     * new reviews were recorded, or null when none were read (not
     * connected, switched off, or Google refused: the reason is kept).
     */
    public function import(ReputationSource $source): ?int
    {
        $connection = $source->googleConnection;

        if (! $connection instanceof GoogleConnection || blank($source->gbp_location) || ! $source->is_active) {
            return null;
        }

        $location = (string) $source->gbp_location;
        $since = $source->gbp_imported_at !== null
            ? CarbonImmutable::parse($source->gbp_imported_at)->subDay()
            : CarbonImmutable::now()->subDays(max(1, (int) config('fynnhub.google.business_review_days')));
        $oldestOpen = $source->items()->whereIn('status', ReputationStatus::open())->whereNotNull('external_id')->min('published_at');

        if ($oldestOpen !== null) {
            $since = $since->min(CarbonImmutable::parse($oldestOpen));
        }
        $reviews = [];
        $token = null;

        try {
            for ($page = 0; $page < self::MaxPages; $page++) {
                $response = $this->api->get($connection, GoogleConnection::BusinessProfileScope, 'gbp_reviews', $this->profile->url('business_profile_url', $location.'/reviews'), ['pageSize' => 50, 'orderBy' => 'updateTime desc'] + array_filter(['pageToken' => $token]));

                if (! $response->successful()) {
                    return $this->failed($source, $this->profile->describe($response, $location, $connection));
                }

                $older = false;

                foreach ((array) $response->get('reviews', []) as $review) {
                    if (! is_array($review)) {
                        continue;
                    }

                    if ($this->time(data_get($review, 'updateTime'))?->lessThan($since) ?? false) {
                        $older = true;

                        continue;
                    }

                    $reviews[] = $review;
                }

                $token = $response->get('nextPageToken');

                if ($older || ! is_string($token) || $token === '') {
                    break;
                }
            }
        } catch (GoogleOAuthException $exception) {
            return $this->failed($source, $exception->getMessage());
        }

        $recorded = 0;

        foreach ($reviews as $review) {
            $recorded += $this->apply($source, $review) ? 1 : 0;
        }

        $source->forceFill(['gbp_imported_at' => now(), 'gbp_last_error' => null])->save();
        $this->alerts->resolve($this->alertKey($source), 'Reviews were read from Google.');

        return $recorded;
    }

    /**
     * Posts the approved reply to the review on Google and records it as
     * the response. Posting again replaces the reply on Google, so a reply
     * whose answer was lost can be posted again.
     *
     * @throws ValidationException
     */
    public function reply(ReputationItem $item, User $actor): ReputationItem
    {
        $source = $item->source;
        $connection = $source->googleConnection;

        if (! $connection instanceof GoogleConnection || blank($source->gbp_location) || blank($item->external_id)) {
            throw ValidationException::withMessages(['reply' => 'This review was not read from Google: post the reply on the platform and record it.']);
        }

        if ($item->status !== ReputationStatus::Approved) {
            throw ValidationException::withMessages(['reply' => 'Approve the reply before posting it.']);
        }

        $text = trim((string) $item->reply_draft);

        if (strlen($text) > self::ReplyMaxBytes) {
            throw ValidationException::withMessages(['reply' => 'Google takes replies of up to '.self::ReplyMaxBytes.' bytes; this one has '.strlen($text).'. Shorten it and approve it again.']);
        }

        $location = (string) $source->gbp_location;

        try {
            $response = $this->api->put($connection, GoogleConnection::BusinessProfileScope, 'gbp_reply', $this->profile->url('business_profile_url', $location.'/reviews/'.rawurlencode((string) $item->external_id).'/reply'), ['comment' => $text]);
        } catch (GoogleOAuthException $exception) {
            throw ValidationException::withMessages(['reply' => $exception->getMessage()]);
        }

        if (! $response->successful()) {
            throw ValidationException::withMessages(['reply' => match (true) {
                $response->status === 404 => 'Google has no such review any more: it may have been removed ('.GoogleApi::reason($response).').',
                GoogleApi::isTemporary($response) => 'Google could not take the reply now ('.($response->status ?? 'no answer').': '.GoogleApi::reason($response).'). Try again: posting again replaces the reply rather than adding one.',
                default => $this->profile->describe($response, $location, $connection),
            }]);
        }

        return $this->reputation->markResponded($item, $text, now()->toIso8601String(), $actor);
    }

    /**
     * Records a review read from Google, or updates the one recorded
     * before. Returns whether it was new.
     *
     * @param  array<string, mixed>  $review
     */
    private function apply(ReputationSource $source, array $review): bool
    {
        $reviewId = (string) (data_get($review, 'reviewId') ?: Str::afterLast((string) data_get($review, 'name', ''), '/reviews/'));

        if ($reviewId === '' || str_contains($reviewId, '/')) {
            return false;
        }

        $rating = self::Stars[(string) data_get($review, 'starRating')] ?? null;
        $body = (string) data_get($review, 'comment', '');
        $item = $source->items()->where('fingerprint', Reputation::fingerprintOfId($reviewId))->first();
        $isNew = $item === null;

        if ($isNew) {
            $published = $this->time(data_get($review, 'createTime')) ?? CarbonImmutable::now();

            try {
                $item = $this->reputation->record($source, [
                    'external_id' => $reviewId,
                    'author_name' => data_get($review, 'reviewer.isAnonymous') === true ? null : data_get($review, 'reviewer.displayName'),
                    'rating' => $rating,
                    'body' => $body,
                    'published_at' => $published->min(CarbonImmutable::now())->toIso8601String(),
                ]);
            } catch (ValidationException) {
                return false;
            }

            if ($item === null) {
                return false;
            }
        } else {
            $this->reputation->revise($item, $rating, $body);
        }

        $reply = data_get($review, 'reviewReply.comment');

        if (is_string($reply) && trim($reply) !== '') {
            $this->reputation->respondedOnPlatform($item, $reply, $this->time(data_get($review, 'reviewReply.updateTime')) ?? CarbonImmutable::now());
        }

        return $isNew;
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private function failed(ReputationSource $source, string $reason): null
    {
        $source->forceFill(['gbp_last_error' => Str::limit($reason, 500, '')])->save();
        $this->alerts->raise(
            $this->alertKey($source),
            AlertSeverity::Warning,
            'Reviews were not read from Google',
            $source->name.': '.$reason,
            Integration::Google,
            ['reputation_source' => $source->getKey()],
        );

        return null;
    }

    private function alertKey(ReputationSource $source): string
    {
        return 'google.business_reviews.'.$source->getKey();
    }
}
