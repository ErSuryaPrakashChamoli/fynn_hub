<?php

namespace App\Services\Meta;

use App\Enums\Integration;
use App\Services\Monitoring\HttpCallLogger;
use App\Services\Outbound\RemoteResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * The Meta Graph API calls FynnHub needs for Lead Ads, publishing,
 * insights, comments and WhatsApp. Every call with a user, system-user or
 * Page token also sends `appsecret_proof`.
 *
 * Real use requires a Meta app with the leads_retrieval,
 * pages_manage_metadata, pages_show_list, pages_read_engagement and
 * ads_read permissions approved, and for comments pages_read_user_content,
 * pages_manage_engagement and instagram_manage_comments (see
 * docs/DEPLOYMENT.md, Meta section).
 */
class MetaGraphClient
{
    public function __construct(private HttpCallLogger $logger) {}

    public function isConfigured(): bool
    {
        return filled(config('fynnhub.meta.app_id')) && filled(config('fynnhub.meta.app_secret'));
    }

    public function lead(string $leadgenId, string $token): RemoteResponse
    {
        return $this->request('GET', $leadgenId, ['fields' => config('fynnhub.meta.lead_fields')], $token, 'lead');
    }

    public function debugToken(string $token): RemoteResponse
    {
        return $this->request('GET', 'debug_token', [
            'input_token' => $token,
            'access_token' => config('fynnhub.meta.app_id').'|'.config('fynnhub.meta.app_secret'),
        ], null, 'debug_token');
    }

    /**
     * Pages (and their Page tokens and linked Instagram accounts) the token can manage.
     */
    public function pages(string $token): RemoteResponse
    {
        return $this->request('GET', 'me/accounts', ['fields' => 'id,name,access_token,instagram_business_account{id,username}', 'limit' => 100], $token, 'pages');
    }

    public function forms(string $pageId, string $token): RemoteResponse
    {
        return $this->request('GET', $pageId.'/leadgen_forms', ['fields' => 'id,name,status,locale,questions', 'limit' => 100], $token, 'forms');
    }

    /**
     * Leads of one form created after `$since` (Meta keeps leads for 90 days).
     */
    public function formLeads(string $formId, string $token, ?int $since = null, ?string $after = null): RemoteResponse
    {
        $query = ['fields' => config('fynnhub.meta.lead_fields'), 'limit' => 100];

        if ($since !== null) {
            $query['filtering'] = json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $since]]);
        }

        if ($after !== null) {
            $query['after'] = $after;
        }

        return $this->request('GET', $formId.'/leads', $query, $token, 'form_leads');
    }

    public function subscribePage(string $pageId, string $pageToken): RemoteResponse
    {
        return $this->request('POST', $pageId.'/subscribed_apps', ['subscribed_fields' => 'leadgen'], $pageToken, 'subscribe_page');
    }

    /**
     * Read fields of a Graph node (a Page, an Instagram account, a post).
     */
    public function node(string $id, string $fields, string $token, string $operation = 'node'): RemoteResponse
    {
        return $this->request('GET', $id, ['fields' => $fields], $token, $operation);
    }

    /**
     * A WhatsApp message from a Cloud API phone number (needs
     * whatsapp_business_messaging). The body is JSON and the token goes in
     * the Authorization header, as the Cloud API expects.
     *
     * @param  array<string, mixed>  $message
     */
    public function sendWhatsAppMessage(string $phoneNumberId, array $message, string $token): RemoteResponse
    {
        if (! $this->isConfigured()) {
            return new RemoteResponse(null, error: 'Meta is not configured (META_APP_ID, META_APP_SECRET).');
        }

        $url = rtrim((string) config('fynnhub.meta.graph_url'), '/').'/'.config('fynnhub.meta.graph_version').'/'.$phoneNumberId.'/messages';
        $query = ['appsecret_proof' => self::appSecretProof($token)];
        $started = hrtime(true);

        try {
            $response = Http::timeout((int) config('fynnhub.meta.timeout'))->connectTimeout(5)->acceptJson()->withUserAgent('FynnHub/1.0')
                ->withToken($token)
                ->withQueryParameters($query)
                ->post($url, $message);
            $json = $response->json();

            $result = new RemoteResponse(
                $response->status(),
                is_array($json) ? $json : null,
                $this->elapsed($started),
                $response->successful() ? null : 'Meta answered '.$response->status().': '.Str::limit((string) data_get($json, 'error.message', 'no message'), 300),
            );
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach Meta: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::Meta, 'whatsapp_send', 'POST', $url.'?'.http_build_query($query), $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    /**
     * Server events for a dataset (Pixel) through the Conversions API. The
     * token is the dataset's own, generated in Events Manager or by a
     * system user with access to the dataset, so it is not proved with
     * FLI's app secret, and FLI's Meta app need not be set up.
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function sendConversionEvents(string $datasetId, array $events, string $token, ?string $testEventCode = null): RemoteResponse
    {
        $url = rtrim((string) config('fynnhub.meta.graph_url'), '/').'/'.config('fynnhub.meta.graph_version').'/'.$datasetId.'/events';
        $query = ['access_token' => $token];
        $body = array_filter(['data' => $events, 'test_event_code' => $testEventCode], fn (mixed $value): bool => $value !== null);
        $started = hrtime(true);

        try {
            $response = Http::timeout((int) config('fynnhub.meta.timeout'))->connectTimeout(5)->acceptJson()->withUserAgent('FynnHub/1.0')
                ->withQueryParameters($query)
                ->post($url, $body);
            $json = $response->json();

            $result = new RemoteResponse(
                $response->status(),
                is_array($json) ? $json : null,
                $this->elapsed($started),
                $response->successful() ? null : 'Meta answered '.$response->status().': '.Str::limit((string) data_get($json, 'error.error_user_msg', data_get($json, 'error.message', 'no message')), 300),
            );
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach Meta: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::Meta, 'conversions_send', 'POST', $url.'?'.http_build_query($query), $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    /**
     * A text or link post on a Page (needs pages_manage_posts).
     */
    public function publishPagePost(string $pageId, string $message, ?string $link, string $pageToken): RemoteResponse
    {
        return $this->request('POST', $pageId.'/feed', array_filter(['message' => $message, 'link' => $link], fn (?string $value): bool => filled($value)), $pageToken, 'publish_page_post');
    }

    /**
     * A photo post on a Page; Meta fetches the image from the URL.
     */
    public function publishPagePhoto(string $pageId, string $imageUrl, string $caption, string $pageToken): RemoteResponse
    {
        return $this->request('POST', $pageId.'/photos', ['url' => $imageUrl, 'caption' => $caption], $pageToken, 'publish_page_photo');
    }

    /**
     * Step one of an Instagram post: a media container for an image the
     * platform fetches from the URL (needs instagram_content_publish).
     */
    public function createInstagramMedia(string $instagramAccountId, string $imageUrl, string $caption, string $pageToken): RemoteResponse
    {
        return $this->request('POST', $instagramAccountId.'/media', ['image_url' => $imageUrl, 'caption' => $caption], $pageToken, 'instagram_create_media');
    }

    /**
     * Step two: publish the container.
     */
    public function publishInstagramMedia(string $instagramAccountId, string $creationId, string $pageToken): RemoteResponse
    {
        return $this->request('POST', $instagramAccountId.'/media_publish', ['creation_id' => $creationId], $pageToken, 'instagram_publish_media');
    }

    /**
     * Daily figures per ad of an ad account, with each ad's ad set and
     * campaign (needs ads_read), one page of at most 500 rows; pass the
     * previous page's `after` cursor for more.
     */
    public function adInsights(string $adAccountId, string $since, string $until, string $token, ?string $after = null): RemoteResponse
    {
        return $this->request('GET', $adAccountId.'/insights', array_filter([
            'level' => 'ad',
            'time_increment' => 1,
            'time_range' => json_encode(['since' => $since, 'until' => $until]),
            'fields' => 'campaign_id,campaign_name,adset_id,adset_name,ad_id,ad_name,spend,impressions,clicks,actions,account_currency,date_start',
            'limit' => 500,
            'after' => $after,
        ], fn (mixed $value): bool => $value !== null), $token, 'ad_insights');
    }

    /**
     * Lifetime insights of a post or Instagram media: `data[]` with each
     * metric's `name` and `values[0].value`. Page posts need Page insights
     * access; Instagram media needs instagram_manage_insights.
     */
    public function objectInsights(string $id, string $metrics, string $token, string $operation = 'object_insights'): RemoteResponse
    {
        return $this->request('GET', $id.'/insights', ['metric' => $metrics], $token, $operation);
    }

    /**
     * Posts on a Page's feed from `$since` (a Unix time): the Page's own,
     * visitors' and public posts tagging it, one page of at most 25; pass
     * the previous page's `after` cursor for more. Needs
     * pages_read_engagement and pages_read_user_content.
     */
    public function pageFeed(string $pageId, int $since, string $token, ?string $after = null): RemoteResponse
    {
        return $this->request('GET', $pageId.'/feed', $this->withCursor([
            'fields' => 'id,from,message,created_time,permalink_url,is_published',
            'since' => $since,
            'limit' => 25,
        ], $after), $token, 'page_feed');
    }

    /**
     * Comments on a Facebook post, replies included, oldest first, one page
     * of at most 100.
     */
    public function postComments(string $postId, string $token, ?string $after = null): RemoteResponse
    {
        return $this->request('GET', $postId.'/comments', $this->withCursor([
            'fields' => 'id,from,message,created_time,permalink_url,parent',
            'filter' => 'stream',
            'limit' => 100,
        ], $after), $token, 'post_comments');
    }

    /**
     * Answers a Facebook comment as the Page (needs pages_manage_engagement).
     */
    public function replyToComment(string $commentId, string $message, string $token): RemoteResponse
    {
        return $this->request('POST', $commentId.'/comments', ['message' => $message], $token, 'comment_reply');
    }

    /**
     * Media of an Instagram professional account from `$since` (a Unix
     * time), one page of at most 25.
     */
    public function instagramMedia(string $instagramAccountId, int $since, string $token, ?string $after = null): RemoteResponse
    {
        return $this->request('GET', $instagramAccountId.'/media', $this->withCursor([
            'fields' => 'id,timestamp,permalink,comments_count',
            'since' => $since,
            'limit' => 25,
        ], $after), $token, 'instagram_media');
    }

    /**
     * Top-level comments on Instagram media with their replies, newest
     * first, at most 50 a page (needs instagram_manage_comments).
     */
    public function instagramComments(string $mediaId, string $token, ?string $after = null): RemoteResponse
    {
        return $this->request('GET', $mediaId.'/comments', $this->withCursor([
            'fields' => 'id,text,timestamp,username,from,hidden,replies{id,text,timestamp,username,from}',
            'limit' => 50,
        ], $after), $token, 'instagram_comments');
    }

    /**
     * Media in which other Instagram users tagged the account, posted after
     * `$postedAfter` (ISO 8601). Meta filters each page after choosing it,
     * so a page can be short or empty while more follow.
     */
    public function instagramTags(string $instagramAccountId, string $postedAfter, string $token, ?string $after = null): RemoteResponse
    {
        return $this->request('GET', $instagramAccountId.'/tags', $this->withCursor([
            'fields' => 'id,caption,timestamp,permalink,username',
            'posted_after' => $postedAfter,
            'limit' => 25,
        ], $after), $token, 'instagram_tags');
    }

    /**
     * Answers a top-level Instagram comment as the account (needs
     * instagram_manage_comments).
     */
    public function replyToInstagramComment(string $commentId, string $message, string $token): RemoteResponse
    {
        return $this->request('POST', $commentId.'/replies', ['message' => $message], $token, 'instagram_comment_reply');
    }

    public static function appSecretProof(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('fynnhub.meta.app_secret'));
    }

    /**
     * The Graph error code of a failed response (190 = invalid or expired token).
     */
    public static function errorCode(RemoteResponse $response): ?int
    {
        $code = $response->get('error.code');

        return is_numeric($code) ? (int) $code : null;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function request(string $method, string $path, array $query, ?string $token, string $operation): RemoteResponse
    {
        if (! $this->isConfigured()) {
            return new RemoteResponse(null, error: 'Meta is not configured (META_APP_ID, META_APP_SECRET).');
        }

        if ($token !== null) {
            $query['access_token'] = $token;
            $query['appsecret_proof'] = self::appSecretProof($token);
        }

        $url = rtrim((string) config('fynnhub.meta.graph_url'), '/').'/'.config('fynnhub.meta.graph_version').'/'.ltrim($path, '/');
        $started = hrtime(true);

        try {
            $pending = Http::timeout((int) config('fynnhub.meta.timeout'))->connectTimeout(5)->acceptJson()->withUserAgent('FynnHub/1.0');
            $response = $method === 'GET' ? $pending->get($url, $query) : $pending->asForm()->post($url, $query);
            $json = $response->json();

            $result = new RemoteResponse(
                $response->status(),
                is_array($json) ? $json : null,
                $this->elapsed($started),
                $response->successful() ? null : 'Meta answered '.$response->status().': '.Str::limit((string) data_get($json, 'error.message', 'no message'), 300),
            );
        } catch (ConnectionException $exception) {
            $result = new RemoteResponse(null, null, $this->elapsed($started), 'Could not reach Meta: '.Str::limit($exception->getMessage(), 300));
        }

        $this->logger->record(Integration::Meta, $operation, $method, $url.'?'.http_build_query($query), $result->status, $result->durationMs, $result->successful(), $result->error);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function withCursor(array $query, ?string $after): array
    {
        return $after === null ? $query : $query + ['after' => $after];
    }

    private function elapsed(int $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
