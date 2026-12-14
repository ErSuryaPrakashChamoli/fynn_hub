<?php

namespace App\Services\Social\Publishers;

use App\Enums\SocialPlatform;
use App\Models\AssetVersion;
use App\Models\MetaPage;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Services\Meta\MetaGraphClient;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Publishes to a Facebook Page (text, link or one photo) and to the
 * Instagram professional account linked to it (one photo), with the Page's
 * token. Media is handed to Meta as a short-lived link it fetches.
 *
 * Needs a Meta app with pages_manage_posts and instagram_content_publish
 * approved. A failure before anything was posted is retried; a failure
 * after the post was sent is left for a person to check, so nothing is
 * posted twice.
 */
class MetaGraphPublisher implements SocialPublisher
{
    /**
     * Graph error codes for missing or expired access.
     *
     * @var list<int>
     */
    private const array AccessErrors = [10, 102, 190, 200, 210, 230, 299];

    /**
     * Graph error codes for throttling and temporary trouble.
     *
     * @var list<int>
     */
    private const array TemporaryErrors = [1, 2, 4, 17, 32, 341, 368, 613];

    public function __construct(private MetaGraphClient $graph) {}

    public function publish(Publication $publication, SocialAccount $account, array $media): PublishResult
    {
        if (! $this->graph->isConfigured()) {
            return PublishResult::failed('Meta is not configured (META_APP_ID, META_APP_SECRET).');
        }

        $page = $account->metaPage;
        $token = $page?->graphToken();

        if ($page === null || blank($token)) {
            return PublishResult::failed('The Meta Page of this account is not connected any more.', accessProblem: true);
        }

        $text = (string) ($publication->payload['text'] ?? '');
        $image = $media[0] ?? null;

        try {
            $imageUrl = $image === null ? null : $this->mediaLink($image);
        } catch (RuntimeException) {
            return PublishResult::failed('Automatic posting needs the media on storage that can share links with Meta (an S3-compatible disk).');
        }

        return match ($account->platform) {
            SocialPlatform::Facebook => $this->facebook($page, (string) $token, $text, $publication->payload['link_url'] ?? null, $imageUrl),
            SocialPlatform::Instagram => $this->instagram($page, (string) $token, $text, $imageUrl),
            default => PublishResult::failed("Meta cannot publish to {$account->platform->getLabel()}."),
        };
    }

    public function insights(SocialAccount $account, string $externalId): ?array
    {
        $token = $account->metaPage?->graphToken();

        if (blank($token) || ! $this->graph->isConfigured()) {
            return null;
        }

        if ($account->platform === SocialPlatform::Instagram) {
            $response = $this->graph->node($externalId, 'like_count,comments_count', (string) $token, 'instagram_insights');

            return $response->successful()
                ? ['likes' => (int) $response->get('like_count', 0), 'comments' => (int) $response->get('comments_count', 0)]
                : null;
        }

        $response = $this->graph->node($externalId, 'reactions.summary(true).limit(0),comments.summary(true).limit(0),shares', (string) $token, 'page_post_insights');

        return $response->successful()
            ? [
                'reactions' => (int) $response->get('reactions.summary.total_count', 0),
                'comments' => (int) $response->get('comments.summary.total_count', 0),
                'shares' => (int) $response->get('shares.count', 0),
            ]
            : null;
    }

    private function facebook(MetaPage $page, string $token, string $text, ?string $link, ?string $imageUrl): PublishResult
    {
        $response = $imageUrl === null
            ? $this->graph->publishPagePost($page->page_id, $text, $link, $token)
            : $this->graph->publishPagePhoto($page->page_id, $imageUrl, $text, $token);

        if ($response->successful()) {
            $id = (string) ($response->get('post_id') ?? $response->get('id'));

            return PublishResult::published($id, 'https://www.facebook.com/'.$id);
        }

        return $this->failure($response, sent: true);
    }

    private function instagram(MetaPage $page, string $token, string $text, ?string $imageUrl): PublishResult
    {
        if (blank($page->instagram_account_id)) {
            return PublishResult::failed('No Instagram account is linked to this Page.', accessProblem: true);
        }

        if ($imageUrl === null) {
            return PublishResult::failed('Instagram needs an image.');
        }

        $container = $this->graph->createInstagramMedia($page->instagram_account_id, $imageUrl, $text, $token);

        if (! $container->successful() || blank($container->get('id'))) {
            return $this->failure($container, sent: false);
        }

        $published = $this->graph->publishInstagramMedia($page->instagram_account_id, (string) $container->get('id'), $token);

        if (! $published->successful()) {
            return $this->failure($published, sent: true);
        }

        $id = (string) $published->get('id');
        $permalink = $this->graph->node($id, 'permalink', $token, 'instagram_permalink')->get('permalink');

        return PublishResult::published($id, is_string($permalink) ? $permalink : null);
    }

    /**
     * A failed call: retried when nothing can have been posted, otherwise
     * left for a person to check.
     */
    private function failure(RemoteResponse $response, bool $sent): PublishResult
    {
        $error = $response->error ?? 'Meta did not accept the post.';
        $code = MetaGraphClient::errorCode($response);

        return match (true) {
            in_array($code, self::AccessErrors, true) => PublishResult::failed($error, accessProblem: true),
            $response->status === 429 || in_array($code, self::TemporaryErrors, true) => PublishResult::retry($error),
            $response->status === null || $response->status >= 500 => $sent
                ? PublishResult::unconfirmed($error.' Meta may have published it: check the account and confirm.')
                : PublishResult::retry($error),
            default => PublishResult::failed($error),
        };
    }

    /**
     * A link Meta can fetch the file from for a limited time.
     */
    private function mediaLink(AssetVersion $version): string
    {
        return Storage::disk($version->disk)->temporaryUrl($version->path, now()->addMinutes((int) config('fynnhub.social.media_link_minutes')));
    }
}
