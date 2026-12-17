<?php

namespace App\Services\Social\Publishers;

use App\Enums\SocialPlatform;
use App\Models\AssetVersion;
use App\Models\GoogleConnection;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Services\Google\GoogleApi;
use App\Services\Google\GoogleBusinessProfile;
use App\Services\Google\GoogleOAuthException;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Publishes an update (text, with a "Learn more" link and one photo when
 * the post has them) to a Google Business Profile location as the
 * connected Google account, through the Business Profile API v4 local
 * posts method. The photo is handed to Google as a short-lived link it
 * fetches.
 *
 * Needs Google's approval of the project's access to the Business Profile
 * APIs. A failure before anything was posted is retried; a post Google may
 * have made is left for a person to check, so nothing is posted twice.
 * Google gives no per-post figures or followers through this API.
 */
class GoogleBusinessPublisher implements SocialPublisher
{
    public function __construct(private GoogleApi $api, private GoogleBusinessProfile $profile) {}

    public function publish(Publication $publication, SocialAccount $account, array $media): PublishResult
    {
        $connection = $account->googleConnection;
        $location = (string) $account->external_id;

        if ($account->platform !== SocialPlatform::GoogleBusiness || ! GoogleBusinessProfile::isLocation($location)) {
            return PublishResult::failed('This account is not a Google Business Profile location.');
        }

        if (! $connection instanceof GoogleConnection || ! $connection->isUsable(GoogleConnection::BusinessProfileScope)) {
            return PublishResult::failed('The Google account of this location is not connected for Google Business Profile any more: connect it again under Integrations → Google accounts.', accessProblem: true);
        }

        $image = $media[0] ?? null;

        if ($image !== null && ! str_starts_with((string) $image->mime_type, 'image/')) {
            return PublishResult::failed('Google Business Profile posts made automatically take one photo, not a video.');
        }

        try {
            $imageUrl = $image === null ? null : $this->mediaLink($image);
        } catch (RuntimeException) {
            return PublishResult::failed('Automatic posting needs the media on storage that can share links with Google (an S3-compatible disk).');
        }

        $link = $publication->payload['link_url'] ?? null;
        $post = array_filter([
            'languageCode' => str_replace('_', '-', (string) config('app.locale')),
            'summary' => (string) ($publication->payload['text'] ?? ''),
            'topicType' => 'STANDARD',
            'callToAction' => is_string($link) && $link !== '' ? ['actionType' => 'LEARN_MORE', 'url' => $link] : null,
            'media' => $imageUrl === null ? null : [['mediaFormat' => 'PHOTO', 'sourceUrl' => $imageUrl]],
        ], fn (mixed $value): bool => $value !== null);

        try {
            $response = $this->api->post($connection, GoogleConnection::BusinessProfileScope, 'gbp_local_post', $this->profile->url('business_profile_url', $location.'/localPosts'), $post);
        } catch (GoogleOAuthException $exception) {
            return $exception->temporary
                ? PublishResult::retry($exception->getMessage())
                : PublishResult::failed($exception->getMessage(), accessProblem: true);
        }

        if (! $response->successful()) {
            return $this->failure($response, $location, $connection);
        }

        if ($response->get('state') === 'REJECTED') {
            return PublishResult::failed('Google rejected the post: it breaks Google\'s content policies for Business Profile posts.');
        }

        $name = $response->get('name');

        if (! is_string($name) || $name === '') {
            return PublishResult::unconfirmed('Google accepted the post but did not say which it is: check the profile and confirm.');
        }

        $url = $response->get('searchUrl');

        return PublishResult::published($name, is_string($url) && $url !== '' ? $url : null);
    }

    public function insights(SocialAccount $account, string $externalId): ?array
    {
        return null;
    }

    public function followers(SocialAccount $account): ?int
    {
        return null;
    }

    /**
     * A refused post: access problems need a person, throttling and a
     * refused access token (renewed on the next call) are retried, and a
     * post Google may have made is left for a person to check.
     */
    private function failure(RemoteResponse $response, string $location, GoogleConnection $connection): PublishResult
    {
        $reason = $this->profile->describe($response, $location, $connection);

        return match (true) {
            $response->status === 401 => PublishResult::retry($reason),
            in_array($response->status, [403, 404], true) => PublishResult::failed($reason, accessProblem: true),
            $response->status === 429 => PublishResult::retry('Google Business Profile could not take the post now (429: '.GoogleApi::reason($response).'). It is tried again.'),
            $response->status === null || $response->status >= 500 => PublishResult::unconfirmed('Google did not confirm the post ('.($response->status ?? 'no answer').': '.GoogleApi::reason($response).'). It may have been published: check the profile and confirm.'),
            default => PublishResult::failed('Google Business Profile refused the post ('.$response->status.': '.GoogleApi::reason($response).').'),
        };
    }

    /**
     * A link Google can fetch the photo from for a limited time.
     */
    private function mediaLink(AssetVersion $version): string
    {
        return Storage::disk($version->disk)->temporaryUrl($version->path, now()->addMinutes((int) config('fynnhub.social.media_link_minutes')));
    }
}
