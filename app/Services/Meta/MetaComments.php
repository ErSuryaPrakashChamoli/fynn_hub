<?php

namespace App\Services\Meta;

use App\Enums\AlertSeverity;
use App\Enums\Integration;
use App\Enums\ReplyTarget;
use App\Enums\ReputationKind;
use App\Enums\ReputationPlatform;
use App\Enums\ReputationStatus;
use App\Jobs\ImportMetaComments;
use App\Models\MetaPage;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Services\Monitoring\AlertManager;
use App\Services\Outbound\RemoteResponse;
use App\Services\Reputation\Reputation;
use Carbon\CarbonImmutable;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * A Facebook or Instagram review source read through a connected Meta
 * Page, every hour: comments on the client's own posts of the last
 * `fynnhub.meta.comment_days` days, posts by others on or tagging the
 * Page, and on Instagram posts that tag the account, recorded as mentions.
 * A reply the Page or account posted under a comment counts as the
 * response. An approved reply can be posted under a comment from FLI.
 *
 * Facebook gives comments oldest first, so at most `MaxCommentPages` pages
 * of each post are read; Instagram gives only top-level comments, newest
 * first. Instagram @mentions in other accounts' captions and comments are
 * only sent by webhook and are not read. Facebook recommendations are no
 * longer available through the Graph API (v22.0 and later).
 */
class MetaComments
{
    public const string ChannelComments = 'post comments';

    public const string ChannelPagePosts = 'posts about the Page';

    public const string ChannelTags = 'posts tagging the account';

    /**
     * Most pages of 25 posts or media read in one import.
     */
    private const int MaxPostPages = 4;

    /**
     * Most pages of comments read for one post (100 on Facebook, 50 on
     * Instagram).
     */
    private const int MaxCommentPages = 20;

    /**
     * Most pages of tagged media read in one import.
     */
    private const int MaxTagPages = 4;

    /**
     * Graph error codes for missing or expired access.
     *
     * @var list<int>
     */
    private const array AccessErrors = [10, 102, 190, 200, 210, 230, 283, 299];

    /**
     * Graph error codes for throttling and temporary trouble.
     *
     * @var list<int>
     */
    private const array TemporaryErrors = [1, 2, 4, 17, 32, 341, 613, 80001];

    public function __construct(
        private MetaGraphClient $graph,
        private Reputation $reputation,
        private AlertManager $alerts,
    ) {}

    /**
     * Reads the source's comments and mentions through one of the client's
     * connected Meta Pages from now on, after checking that Meta lets FLI
     * read them, and imports them.
     *
     * @throws ValidationException
     */
    public function connect(ReputationSource $source, ?int $metaPageId): ReputationSource
    {
        if (! self::reads($source->platform)) {
            throw ValidationException::withMessages(['meta_page_id' => 'Only a Facebook or Instagram source can read comments from Meta.']);
        }

        if (! $source->is_active) {
            throw ValidationException::withMessages(['meta_page_id' => 'This source is switched off.']);
        }

        $page = $metaPageId === null ? null : MetaPage::query()->whereKey($metaPageId)->where('workspace_id', $source->workspace_id)->first();
        $problem = match (true) {
            $page === null => 'Choose a connected Meta Page of this client.',
            ! $page->is_active || blank($page->graphToken()) => "{$page->name} is not connected any more: connect it again under Integrations → Meta connections.",
            $source->platform === ReputationPlatform::Instagram && blank($page->instagram_account_id) => "{$page->name} has no linked Instagram professional account.",
            ! $this->graph->isConfigured() => 'Meta is not configured (META_APP_ID, META_APP_SECRET).',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['meta_page_id' => $problem]);
        }

        $since = CarbonImmutable::now()->subDay()->getTimestamp();
        $check = $source->platform === ReputationPlatform::Instagram
            ? $this->graph->instagramMedia((string) $page->instagram_account_id, $since, (string) $page->graphToken())
            : $this->graph->pageFeed($page->page_id, $since, (string) $page->graphToken());

        if (! $check->successful()) {
            throw ValidationException::withMessages(['meta_page_id' => $this->describe($check, $page, 'Try again in a few minutes.')]);
        }

        $source->forceFill([
            'meta_page_id' => $page->getKey(),
            'meta_imported_at' => $source->meta_page_id === $page->getKey() ? $source->meta_imported_at : null,
            'meta_last_error' => null,
        ])->save();

        ImportMetaComments::dispatch($source->getKey())->afterCommit();

        return $source;
    }

    /**
     * Stops reading the source from Meta; what was read stays.
     */
    public function disconnect(ReputationSource $source): void
    {
        $source->forceFill(['meta_page_id' => null, 'meta_last_error' => null])->save();
        $this->alerts->resolve($this->alertKey($source), 'Comments are no longer read from Meta for this source.');
    }

    /**
     * Reads the recent comments and mentions. Returns how many new items
     * were recorded, or null when nothing was read (not connected, switched
     * off, or Meta refused: the reason is kept).
     */
    public function import(ReputationSource $source): ?int
    {
        $page = $source->metaPage;

        if (! $page instanceof MetaPage || ! $source->is_active || ! self::reads($source->platform)) {
            return null;
        }

        $token = (string) $page->graphToken();

        if (! $page->is_active || $token === '') {
            return $this->failed($source, "{$page->name} is not connected any more: connect it again under Integrations → Meta connections.");
        }

        if (! $this->graph->isConfigured()) {
            return $this->failed($source, 'Meta is not configured (META_APP_ID, META_APP_SECRET).');
        }

        $since = CarbonImmutable::now()->subDays(max(1, (int) config('fynnhub.meta.comment_days')));

        try {
            $recorded = $source->platform === ReputationPlatform::Instagram
                ? $this->importInstagram($source, $page, $token, $since)
                : $this->importFacebook($source, $page, $token, $since);
        } catch (RuntimeException $exception) {
            return $this->failed($source, $exception->getMessage());
        }

        $source->forceFill(['meta_imported_at' => now(), 'meta_last_error' => null])->save();
        $this->alerts->resolve($this->alertKey($source), 'Comments were read from Meta.');

        return $recorded;
    }

    /**
     * Posts the approved reply under the comment as the Page or account and
     * records it as the response. Meta adds a new reply each time, so the
     * same reply is never posted twice from here.
     *
     * @throws ValidationException
     */
    public function reply(ReputationItem $item, User $actor): ReputationItem
    {
        $target = $item->reply_target;
        $page = $item->source->metaPage;

        if (! $target instanceof ReplyTarget || ! $page instanceof MetaPage || blank($item->external_id)) {
            throw ValidationException::withMessages(['reply' => 'This was not read from a Facebook or Instagram comment: post the reply on the platform and record it.']);
        }

        $token = (string) $page->graphToken();

        if (! $page->is_active || $token === '') {
            throw ValidationException::withMessages(['reply' => "{$page->name} is not connected any more: connect it again under Integrations → Meta connections."]);
        }

        if (! $this->graph->isConfigured()) {
            throw ValidationException::withMessages(['reply' => 'Meta is not configured (META_APP_ID, META_APP_SECRET).']);
        }

        $lock = Cache::lock('reputation.reply.'.$item->getKey(), 60);

        if (! $lock->get()) {
            throw ValidationException::withMessages(['reply' => 'This reply is being posted already.']);
        }

        try {
            $item->refresh();

            if ($item->status !== ReputationStatus::Approved) {
                throw ValidationException::withMessages(['reply' => 'Approve the reply before posting it.']);
            }

            $text = trim((string) $item->reply_draft);
            $response = $target === ReplyTarget::FacebookComment
                ? $this->graph->replyToComment((string) $item->external_id, $text, $token)
                : $this->graph->replyToInstagramComment((string) $item->external_id, $text, $token);

            if (! $response->successful()) {
                throw ValidationException::withMessages(['reply' => $this->replyProblem($response, $page, $target)]);
            }

            return $this->reputation->markResponded($item, $text, now()->toIso8601String(), $actor);
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether comments of this platform can be read through a Meta Page.
     */
    public static function reads(ReputationPlatform $platform): bool
    {
        return in_array($platform, [ReputationPlatform::Facebook, ReputationPlatform::Instagram], true);
    }

    /**
     * The client's connected Pages a source of the platform can be read
     * through, by name (an Instagram source needs the Page's linked
     * account).
     *
     * @return array<int, string>
     */
    public static function pageOptions(ReputationSource $source): array
    {
        return MetaPage::query()
            ->where('workspace_id', $source->workspace_id)
            ->where('is_active', true)
            ->when($source->platform === ReputationPlatform::Instagram, fn (Builder $query): Builder => $query->whereNotNull('instagram_account_id'))
            ->orderBy('name')
            ->get()
            ->filter(fn (MetaPage $page): bool => filled($page->graphToken()))
            ->mapWithKeys(fn (MetaPage $page): array => [$page->getKey() => $source->platform === ReputationPlatform::Instagram && filled($page->instagram_username)
                ? "@{$page->instagram_username} ({$page->name})"
                : $page->name])
            ->all();
    }

    private function importFacebook(ReputationSource $source, MetaPage $page, string $token, CarbonImmutable $since): int
    {
        $recorded = 0;
        $posts = $this->pages(fn (?string $after): RemoteResponse => $this->graph->pageFeed($page->page_id, $since->getTimestamp(), $token, $after), self::MaxPostPages, $page);

        foreach ($posts as $post) {
            $postId = (string) ($post['id'] ?? '');
            $created = $this->time($post['created_time'] ?? null);

            if ($postId === '' || $created === null || $created->lessThan($since) || ($post['is_published'] ?? true) === false) {
                continue;
            }

            if ((string) data_get($post, 'from.id') === $page->page_id) {
                $recorded += $this->facebookComments($source, $page, $token, $postId, $post['permalink_url'] ?? null);

                continue;
            }

            $recorded += $this->apply($source, [
                'external_id' => $postId,
                'author_name' => data_get($post, 'from.name'),
                'body' => $post['message'] ?? null,
                'url' => $post['permalink_url'] ?? null,
                'channel' => self::ChannelPagePosts,
                'published_at' => $created,
            ]) ? 1 : 0;
        }

        return $recorded;
    }

    private function facebookComments(ReputationSource $source, MetaPage $page, string $token, string $postId, mixed $postUrl): int
    {
        $recorded = 0;
        $answers = [];
        $comments = $this->pages(fn (?string $after): RemoteResponse => $this->graph->postComments($postId, $token, $after), self::MaxCommentPages, $page);

        foreach ($comments as $comment) {
            $commentId = (string) ($comment['id'] ?? '');

            if ($commentId === '') {
                continue;
            }

            if ((string) data_get($comment, 'from.id') === $page->page_id) {
                $answered = (string) data_get($comment, 'parent.id', '');

                if ($answered !== '' && ! isset($answers[$answered])) {
                    $answers[$answered] = [(string) ($comment['message'] ?? ''), $this->time($comment['created_time'] ?? null)];
                }

                continue;
            }

            $recorded += $this->apply($source, [
                'external_id' => $commentId,
                'author_name' => data_get($comment, 'from.name'),
                'body' => $comment['message'] ?? null,
                'url' => $comment['permalink_url'] ?? $postUrl,
                'channel' => self::ChannelComments,
                'reply_target' => ReplyTarget::FacebookComment,
                'published_at' => $this->time($comment['created_time'] ?? null),
            ]) ? 1 : 0;
        }

        $this->answered($source, $answers);

        return $recorded;
    }

    private function importInstagram(ReputationSource $source, MetaPage $page, string $token, CarbonImmutable $since): int
    {
        $recorded = 0;
        $account = (string) $page->instagram_account_id;
        $media = $this->pages(fn (?string $after): RemoteResponse => $this->graph->instagramMedia($account, $since->getTimestamp(), $token, $after), self::MaxPostPages, $page);

        foreach ($media as $post) {
            $mediaId = (string) ($post['id'] ?? '');
            $created = $this->time($post['timestamp'] ?? null);

            if ($mediaId === '' || $created === null || $created->lessThan($since) || (int) ($post['comments_count'] ?? 0) < 1) {
                continue;
            }

            $recorded += $this->instagramComments($source, $page, $token, $mediaId, $post['permalink'] ?? null);
        }

        $tagged = $this->pages(fn (?string $after): RemoteResponse => $this->graph->instagramTags($account, $since->toIso8601String(), $token, $after), self::MaxTagPages, $page, hasNextLinks: false);

        foreach ($tagged as $post) {
            $mediaId = (string) ($post['id'] ?? '');

            if ($mediaId === '' || $this->isAccount($post, $page)) {
                continue;
            }

            $recorded += $this->apply($source, [
                'external_id' => $mediaId,
                'author_name' => $post['username'] ?? null,
                'body' => $post['caption'] ?? null,
                'url' => $post['permalink'] ?? null,
                'channel' => self::ChannelTags,
                'published_at' => $this->time($post['timestamp'] ?? null),
            ]) ? 1 : 0;
        }

        return $recorded;
    }

    private function instagramComments(ReputationSource $source, MetaPage $page, string $token, string $mediaId, mixed $mediaUrl): int
    {
        $recorded = 0;
        $answers = [];
        $comments = $this->pages(fn (?string $after): RemoteResponse => $this->graph->instagramComments($mediaId, $token, $after), self::MaxCommentPages, $page);

        foreach ($comments as $comment) {
            $commentId = (string) ($comment['id'] ?? '');

            if ($commentId === '' || ($comment['hidden'] ?? false) === true || $this->isAccount($comment, $page)) {
                continue;
            }

            $recorded += $this->apply($source, [
                'external_id' => $commentId,
                'author_name' => $comment['username'] ?? null,
                'body' => $comment['text'] ?? null,
                'url' => $mediaUrl,
                'channel' => self::ChannelComments,
                'reply_target' => ReplyTarget::InstagramComment,
                'published_at' => $this->time($comment['timestamp'] ?? null),
            ]) ? 1 : 0;

            foreach ((array) data_get($comment, 'replies.data', []) as $reply) {
                $time = is_array($reply) && $this->isAccount($reply, $page) ? $this->time($reply['timestamp'] ?? null) : null;

                if ($time !== null && (! isset($answers[$commentId]) || $time->lessThan($answers[$commentId][1]))) {
                    $answers[$commentId] = [(string) ($reply['text'] ?? ''), $time];
                }
            }
        }

        $this->answered($source, $answers);

        return $recorded;
    }

    /**
     * Every item of an edge, page by page, up to `$maxPages`. Meta's next
     * link says when more follow; where an edge gives none (Instagram tags)
     * the cursor is followed while it lasts. A refused page stops the
     * import with the reason.
     *
     * @param  Closure(?string): RemoteResponse  $fetch
     * @return Generator<int, array<string, mixed>>
     */
    private function pages(Closure $fetch, int $maxPages, MetaPage $page, bool $hasNextLinks = true): Generator
    {
        $after = null;

        for ($number = 0; $number < $maxPages; $number++) {
            $response = $fetch($after);

            if (! $response->successful()) {
                throw new RuntimeException($this->describe($response, $page, 'It is tried again at the next reading.'));
            }

            foreach ((array) $response->get('data', []) as $row) {
                if (is_array($row)) {
                    yield $row;
                }
            }

            $after = $response->get('paging.cursors.after');
            $more = ! $hasNextLinks || filled($response->get('paging.next'));

            if (! $more || ! is_string($after) || $after === '') {
                return;
            }
        }
    }

    /**
     * Records a comment or post read from Meta, or takes in its edited
     * text. Returns whether it was new.
     *
     * @param  array{external_id: string, author_name: mixed, body: mixed, url: mixed, channel: string, reply_target?: ReplyTarget, published_at: ?CarbonImmutable}  $data
     */
    private function apply(ReputationSource $source, array $data): bool
    {
        $body = trim((string) $data['body']);
        $existing = $this->item($source, $data['external_id']);

        if ($existing !== null) {
            if ($body !== '') {
                $this->reputation->revise($existing, $existing->rating, $body);
            }

            return false;
        }

        $url = is_string($data['url']) && preg_match('#^https?://\S+$#i', $data['url']) === 1 && mb_strlen($data['url']) <= 500 ? $data['url'] : null;

        try {
            return $this->reputation->record($source, [
                'kind' => ReputationKind::Mention,
                'external_id' => $data['external_id'],
                'author_name' => is_string($data['author_name']) ? $data['author_name'] : null,
                'body' => $body,
                'url' => $url,
                'channel' => $data['channel'],
                'reply_target' => $data['reply_target'] ?? null,
                'published_at' => ($data['published_at'] ?? CarbonImmutable::now())->min(CarbonImmutable::now())->toIso8601String(),
            ]) !== null;
        } catch (ValidationException) {
            return false;
        }
    }

    /**
     * Comments the Page or account answered on the platform count as
     * responded.
     *
     * @param  array<string, array{0: string, 1: ?CarbonImmutable}>  $answers
     */
    private function answered(ReputationSource $source, array $answers): void
    {
        foreach ($answers as $commentId => [$reply, $time]) {
            $item = $this->item($source, (string) $commentId);

            if ($item !== null && trim($reply) !== '') {
                $this->reputation->respondedOnPlatform($item, $reply, $time ?? CarbonImmutable::now());
            }
        }
    }

    private function item(ReputationSource $source, string $externalId): ?ReputationItem
    {
        return $source->items()->where('fingerprint', Reputation::fingerprintOfId($externalId))->first();
    }

    /**
     * Whether an Instagram comment, reply or post is the account's own.
     *
     * @param  array<string, mixed>  $row
     */
    private function isAccount(array $row, MetaPage $page): bool
    {
        $username = (string) ($row['username'] ?? data_get($row, 'from.username', ''));

        return (string) data_get($row, 'from.id') === (string) $page->instagram_account_id
            || ($username !== '' && filled($page->instagram_username) && strcasecmp($username, (string) $page->instagram_username) === 0);
    }

    private function describe(RemoteResponse $response, MetaPage $page, string $whatNext): string
    {
        $code = MetaGraphClient::errorCode($response);
        $reason = $response->error ?? 'Meta gave no reason.';

        return match (true) {
            in_array($code, self::AccessErrors, true) => "Meta refused FLI's access to {$page->name} ({$reason}). Reading comments needs the Page connected with pages_read_user_content, or instagram_manage_comments for Instagram: connect it again under Integrations → Meta connections.",
            $response->status === null, $response->status === 429, $response->status >= 500, in_array($code, self::TemporaryErrors, true) => "Meta could not answer now ({$reason}). {$whatNext}",
            default => $reason,
        };
    }

    private function replyProblem(RemoteResponse $response, MetaPage $page, ReplyTarget $target): string
    {
        $code = MetaGraphClient::errorCode($response);
        $reason = $response->error ?? 'Meta gave no reason.';

        return match (true) {
            $response->status === null, $response->status >= 500 => "Meta did not answer ({$reason}). The reply may have been posted: look under the comment on {$target->platformName()} before posting again. FLI also finds a reply posted there at its next reading.",
            in_array($code, self::AccessErrors, true) => "Meta refused FLI's access to {$page->name} ({$reason}). Replying needs the Page connected with ".($target === ReplyTarget::FacebookComment ? 'pages_manage_engagement' : 'instagram_manage_comments').' under Integrations → Meta connections.',
            $response->status === 429 || in_array($code, self::TemporaryErrors, true) => "Meta is limiting calls now ({$reason}). Try again in a few minutes.",
            $code === 100 => "{$target->platformName()} has no such comment any more, or it cannot be answered ({$reason}).",
            default => $reason,
        };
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
        $source->forceFill(['meta_last_error' => Str::limit($reason, 500, '')])->save();
        $this->alerts->raise(
            $this->alertKey($source),
            AlertSeverity::Warning,
            'Comments were not read from Meta',
            $source->name.': '.$reason,
            Integration::Meta,
            ['reputation_source' => $source->getKey()],
        );

        return null;
    }

    private function alertKey(ReputationSource $source): string
    {
        return 'meta.comments.'.$source->getKey();
    }
}
