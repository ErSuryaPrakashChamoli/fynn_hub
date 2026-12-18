<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Enums\Plan;
use App\Enums\ReplyTarget;
use App\Enums\ReputationKind;
use App\Enums\ReputationPlatform;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Jobs\ImportMetaComments;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\HttpCallLog;
use App\Models\MetaPage;
use App\Models\Organization;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Services\Meta\MetaComments;
use App\Services\Monitoring\AlertManager;
use App\Services\Platform\WorkspaceManager;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret', 'fynnhub.meta.comment_days' => 14]);
    $this->page = MetaPage::factory()->create([
        'workspace_id' => app(WorkspaceManager::class)->defaultFor((int) TenantContext::id())->getKey(),
        'page_id' => '104857600000001',
        'name' => 'Acme Lending',
        'page_access_token' => 'EAAPpagetoken',
        'instagram_account_id' => '17841400000000001',
        'instagram_username' => 'acmelending',
    ]);
    $this->facebook = ReputationSource::factory()->metaComments($this->page)->create(['name' => 'Acme on Facebook']);
    $this->instagram = ReputationSource::factory()->metaComments($this->page, ReputationPlatform::Instagram)->create(['name' => 'Acme on Instagram']);
});

/**
 * A Graph API error body.
 *
 * @return array<string, mixed>
 */
function metaGraphError(int $code, string $message): array
{
    return jsonFixture('meta/graph_error', ['CODE' => (string) $code, 'MESSAGE' => $message]);
}

function importMetaComments(ReputationSource $source): ?int
{
    return app(MetaComments::class)->import($source->fresh());
}

/**
 * Meta answers the Facebook source's feed and the comments of its own post
 * from the fixtures.
 */
function answerFacebookFeed(): void
{
    Http::fake([
        'graph.facebook.com/v27.0/104857600000001/feed*' => Http::response(jsonFixture('meta/page_feed')),
        'graph.facebook.com/v27.0/104857600000001_200000000000003/comments*' => Http::response(jsonFixture('meta/post_comments')),
    ]);
}

/**
 * Meta answers the Instagram source's media, the comments of its first
 * post and the posts tagging it from the fixtures; the tags' next page is
 * empty.
 */
function answerInstagram(): void
{
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001/media*' => Http::response(jsonFixture('meta/instagram_media')),
        'graph.facebook.com/v27.0/17900000000000001/comments*' => Http::response(jsonFixture('meta/instagram_comments')),
        'graph.facebook.com/v27.0/17841400000000001/tags*' => fn (Request $request) => Http::response(isset($request['after']) ? ['data' => []] : jsonFixture('meta/instagram_tags')),
    ]);
}

/**
 * A comment read from Meta with an approved reply.
 */
function approvedMetaComment(ReputationSource $source, ReplyTarget $target, string $commentId = '200000000000003_500000000000002'): ReputationItem
{
    return ReputationItem::factory()->for($source, 'source')->create([
        'workspace_id' => $source->workspace_id,
        'kind' => ReputationKind::Mention,
        'rating' => null,
        'external_id' => $commentId,
        'channel' => MetaComments::ChannelComments,
        'reply_target' => $target,
        'body' => 'Terrible service, nobody answers the phone.',
        'sentiment' => Sentiment::Negative,
        'published_at' => now()->subDay(),
        'status' => ReputationStatus::Approved,
        'reply_draft' => "  We are sorry. We will call you today. \n",
        'approved_at' => now(),
    ]);
}

it('reads the comments on the Page\'s posts and posts by others about the Page', function () {
    answerFacebookFeed();

    expect(importMetaComments($this->facebook))->toBe(3);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/104857600000001/feed?')
        && $request['fields'] === 'id,from,message,created_time,permalink_url,is_published'
        && (int) $request['since'] === CarbonImmutable::parse('2026-12-03 05:30', 'UTC')->getTimestamp()
        && (int) $request['limit'] === 25
        && $request['access_token'] === 'EAAPpagetoken'
        && $request['appsecret_proof'] === hash_hmac('sha256', 'EAAPpagetoken', 'meta-app-secret'));
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/104857600000001_200000000000003/comments?')
        && $request['fields'] === 'id,from,message,created_time,permalink_url,parent'
        && $request['filter'] === 'stream'
        && (int) $request['limit'] === 100);
    Http::assertSentCount(2);

    expect(ReputationItem::query()->orderBy('published_at')->get()->map(fn (ReputationItem $item): array => [
        $item->external_id, $item->kind, $item->author_name, $item->body, $item->published_at->toIso8601String(), $item->channel, $item->reply_target, $item->sentiment, $item->status, $item->reply,
    ])->all())->toBe([
        ['104857600000001_200000000000002', ReputationKind::Mention, 'Rohan Mehta', 'Still waiting for my loan papers after two weeks, very disappointed.', '2026-12-15T10:00:00+00:00', MetaComments::ChannelPagePosts, null, Sentiment::Negative, ReputationStatus::New, null],
        ['200000000000003_500000000000001', ReputationKind::Mention, 'Neha Kapoor', 'What is the interest rate for a two-wheeler loan?', '2026-12-16T06:00:00+00:00', MetaComments::ChannelComments, ReplyTarget::FacebookComment, Sentiment::Neutral, ReputationStatus::NotNeeded, null],
        ['200000000000003_500000000000002', ReputationKind::Mention, null, 'Terrible service, nobody answers the phone.', '2026-12-16T07:15:00+00:00', MetaComments::ChannelComments, ReplyTarget::FacebookComment, Sentiment::Negative, ReputationStatus::Responded, 'We are sorry. Please send us your number and we will call you today.'],
    ])
        ->and(ReputationItem::query()->where('external_id', '200000000000003_500000000000002')->sole())
        ->url->toBe('https://www.facebook.com/104857600000001/posts/200000000000003?comment_id=500000000000002')
        ->responded_at->toEqual(CarbonImmutable::parse('2026-12-16 08:00', 'UTC'))
        ->responded_by_user_id->toBeNull()
        ->and(ReputationItem::query()->where('external_id', '104857600000001_200000000000002')->value('url'))->toBe('https://www.facebook.com/permalink.php?story_fbid=200000000000002&id=104857600000001')
        ->and($this->facebook->fresh())->meta_imported_at->toEqual(now())->meta_last_error->toBeNull()
        ->and(HttpCallLog::query()->orderBy('id')->get()->map(fn (HttpCallLog $log): array => [$log->integration, $log->operation, $log->status_code])->all())->toBe([
            [Integration::Meta, 'page_feed', 200],
            [Integration::Meta, 'post_comments', 200],
        ]);
});

it('reads each comment once and takes in its edited text', function () {
    Http::fake([
        'graph.facebook.com/v27.0/104857600000001/feed*' => Http::response(jsonFixture('meta/page_feed')),
        'graph.facebook.com/v27.0/104857600000001_200000000000003/comments*' => Http::sequence()
            ->push(['data' => [['id' => 'C1', 'from' => ['id' => '600000000000002', 'name' => 'Sunil Rao'], 'message' => 'Terrible service, nobody answers the phone.', 'created_time' => '2026-12-16T07:15:00+0000']]])
            ->push(['data' => [['id' => 'C1', 'from' => ['id' => '600000000000002', 'name' => 'Sunil Rao'], 'message' => 'Terrible service, nobody answers the phone. Update: they called back and fixed it, thank you.', 'created_time' => '2026-12-16T07:15:00+0000']]])
            ->push(['data' => [['id' => 'C1', 'from' => ['id' => '600000000000002', 'name' => 'Sunil Rao'], 'message' => " \n ", 'created_time' => '2026-12-16T07:15:00+0000']]]),
    ]);

    importMetaComments($this->facebook);

    expect(ReputationItem::query()->where('external_id', 'C1')->value('url'))->toBe('https://www.facebook.com/104857600000001/posts/200000000000003');

    $this->travel(1)->hour();

    expect(importMetaComments($this->facebook))->toBe(0)
        ->and(ReputationItem::query()->count())->toBe(2)
        ->and(ReputationItem::query()->where('external_id', 'C1')->sole())
        ->body->toBe('Terrible service, nobody answers the phone. Update: they called back and fixed it, thank you.')
        ->sentiment->toBe(Sentiment::Neutral)
        ->status->toBe(ReputationStatus::NotNeeded)
        ->and(AuditLog::query()->where('action', 'reputation.revised')->sole())->subject_id->toBe(ReputationItem::query()->where('external_id', 'C1')->value('id'));

    importMetaComments($this->facebook);

    expect(ReputationItem::query()->where('external_id', 'C1')->value('body'))->toBe('Terrible service, nobody answers the phone. Update: they called back and fixed it, thank you.');
});

it('follows Meta\'s pages of posts and comments, up to a limit', function () {
    $feedPages = 0;
    $commentPages = 0;
    Http::fake([
        'graph.facebook.com/v27.0/104857600000001/feed*' => function (Request $request) use (&$feedPages) {
            $feedPages++;

            return Http::response(match ($request['after'] ?? null) {
                null => ['data' => [['id' => 'P1', 'from' => ['id' => '104857600000001'], 'created_time' => '2026-12-16T05:30:00+0000']], 'paging' => ['cursors' => ['after' => 'feed-2'], 'next' => 'https://graph.facebook.com/v27.0/104857600000001/feed?after=feed-2']],
                'feed-2' => ['data' => [['id' => 'P2', 'from' => ['id' => '104857600000001'], 'created_time' => '2026-12-10T05:30:00+0000']], 'paging' => ['cursors' => ['after' => 'feed-3']]],
            });
        },
        'graph.facebook.com/v27.0/P1/comments*' => function (Request $request) use (&$commentPages) {
            $commentPages++;

            return Http::response(['data' => [['id' => 'P1_C'.$commentPages, 'message' => 'Terrible service', 'created_time' => '2026-12-16T06:00:00+0000']], 'paging' => ['cursors' => ['after' => 'comments-'.($commentPages + 1)], 'next' => 'https://graph.facebook.com/next']]);
        },
        'graph.facebook.com/v27.0/P2/comments*' => Http::response(['data' => [['id' => 'P2_C1', 'message' => 'Terrible service', 'created_time' => '2026-12-10T06:00:00+0000']]]),
    ]);

    expect(importMetaComments($this->facebook))->toBe(21)
        ->and($feedPages)->toBe(2)
        ->and($commentPages)->toBe(20);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'P1/comments') && ($request['after'] ?? null) === 'comments-20');
});

it('leaves out posts outside the period, unpublished posts and items without an ID or text', function () {
    Http::fake([
        'graph.facebook.com/v27.0/104857600000001/feed*' => Http::response(['data' => [
            'not a post',
            ['id' => 'GARBLED', 'from' => ['id' => '300000000000001'], 'message' => 'Garbled time, very disappointed', 'created_time' => 'sometime last week'],
            ['id' => 'OLD', 'from' => ['id' => '104857600000001'], 'created_time' => '2026-12-03T05:29:59+0000'],
            ['id' => 'EDGE', 'from' => ['id' => '104857600000001'], 'created_time' => '2026-12-03T05:30:00+0000'],
            ['from' => ['id' => '300000000000001'], 'message' => 'No ID, very disappointed', 'created_time' => '2026-12-16T05:30:00+0000'],
            ['id' => 'NOTIME', 'from' => ['id' => '300000000000001'], 'message' => 'No time, very disappointed'],
            ['id' => 'PHOTO', 'from' => ['id' => '300000000000001', 'name' => 'Ravi'], 'created_time' => '2026-12-16T05:30:00+0000'],
            ['id' => 'DRAFT', 'from' => ['id' => '300000000000001'], 'message' => 'Draft, very disappointed', 'created_time' => '2026-12-16T05:30:00+0000', 'is_published' => false],
        ]]),
        'graph.facebook.com/v27.0/EDGE/comments*' => Http::response(['data' => [
            ['message' => 'No ID, terrible', 'created_time' => '2026-12-16T06:00:00+0000'],
            ['id' => 'EDGE_C1', 'message' => 'Terrible', 'created_time' => '2026-12-18T06:00:00+0000', 'permalink_url' => 'javascript:alert(1)'],
            ['id' => 'EDGE_C2', 'from' => ['id' => '104857600000001', 'name' => 'Acme Lending'], 'message' => 'Thanks everyone!', 'created_time' => '2026-12-16T07:00:00+0000'],
            ['id' => 'EDGE_C3', 'from' => ['id' => '104857600000001', 'name' => 'Acme Lending'], 'created_time' => '2026-12-16T07:30:00+0000', 'parent' => ['id' => 'EDGE_C1']],
            ['id' => 'EDGE_C4', 'message' => 'Terrible, still no call', 'created_time' => '2026-12-16T08:00:00+0000', 'permalink_url' => 'https://www.facebook.com/'.str_repeat('a', 476)],
        ]]),
    ]);

    expect(importMetaComments($this->facebook))->toBe(2)
        ->and(ReputationItem::query()->where('external_id', 'EDGE_C1')->sole())
        ->published_at->toEqual(now())
        ->url->toBeNull()
        ->status->toBe(ReputationStatus::New)
        ->and(ReputationItem::query()->where('external_id', 'EDGE_C4')->sole())
        ->url->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'OLD/comments'));
});

it('reads the comments on the Instagram account\'s posts and posts that tag it', function () {
    answerInstagram();

    expect(importMetaComments($this->instagram))->toBe(3);

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/17841400000000001/media?')
        && $request['fields'] === 'id,timestamp,permalink,comments_count'
        && (int) $request['since'] === CarbonImmutable::parse('2026-12-03 05:30', 'UTC')->getTimestamp()
        && (int) $request['limit'] === 25
        && $request['access_token'] === 'EAAPpagetoken');
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/17900000000000001/comments?')
        && $request['fields'] === 'id,text,timestamp,username,from,hidden,replies{id,text,timestamp,username,from}'
        && (int) $request['limit'] === 50);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/17841400000000001/tags?')
        && $request['fields'] === 'id,caption,timestamp,permalink,username'
        && $request['posted_after'] === '2026-12-03T05:30:00+00:00'
        && (int) $request['limit'] === 25
        && ! isset($request['after']));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/tags?') && ($request['after'] ?? null) === 'QVFIUtagsAfter');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '17900000000000002'));

    expect(ReputationItem::query()->orderBy('published_at')->get()->map(fn (ReputationItem $item): array => [
        $item->external_id, $item->author_name, $item->body, $item->url, $item->channel, $item->reply_target, $item->status, $item->reply, $item->responded_at?->toIso8601String(),
    ])->all())->toBe([
        ['17920000000000001', 'vikram.iyer', 'Got my car loan approved in a day with @acmelending', 'https://www.instagram.com/p/DTag00001/', MetaComments::ChannelTags, null, ReputationStatus::NotNeeded, null, null],
        ['17850000000000001', 'anita.rao', 'Love the new offer!', 'https://www.instagram.com/p/DAcme0001/', MetaComments::ChannelComments, ReplyTarget::InstagramComment, ReputationStatus::NotNeeded, null, null],
        ['17850000000000003', 'karan.sethi', 'Worst app ever, my EMI was debited twice', 'https://www.instagram.com/p/DAcme0001/', MetaComments::ChannelComments, ReplyTarget::InstagramComment, ReputationStatus::Responded, 'Sorry Karan, we have refunded the extra EMI.', '2026-12-16T10:00:00+00:00'],
    ]);
});

it('leaves out the Instagram account\'s own comments and posts, and media outside the period', function () {
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001/media*' => Http::response(['data' => [
            ['id' => 'M1', 'timestamp' => '2026-12-16T05:30:00+0000', 'comments_count' => 2],
            ['id' => 'M2', 'timestamp' => '2026-12-03T05:29:59+0000', 'comments_count' => 4],
            ['id' => 'M3', 'comments_count' => 4],
            ['timestamp' => '2026-12-16T05:30:00+0000', 'comments_count' => 4],
        ]]),
        'graph.facebook.com/v27.0/M1/comments*' => Http::response(['data' => [
            ['id' => 'OWN1', 'text' => 'Terrible weather today', 'timestamp' => '2026-12-16T06:00:00+0000', 'from' => ['id' => '17841400000000001']],
            ['id' => 'OWN2', 'text' => 'Terrible weather today', 'timestamp' => '2026-12-16T06:00:00+0000', 'username' => 'AcmeLending'],
            ['id' => 'OWN3', 'text' => 'Terrible weather today', 'timestamp' => '2026-12-16T06:00:00+0000', 'from' => ['id' => '17841400000000077', 'username' => 'acmelending']],
            ['text' => 'Terrible weather, no ID', 'timestamp' => '2026-12-16T06:00:00+0000', 'from' => ['id' => '17841400000000008', 'username' => 'ravi']],
            ['id' => 'THEIRS', 'text' => 'Terrible weather today', 'timestamp' => '2026-12-16T06:00:00+0000', 'from' => ['id' => '17841400000000009', 'username' => 'acmelending.fan']],
        ]]),
        'graph.facebook.com/v27.0/17841400000000001/tags*' => Http::response(['data' => [
            ['id' => 'T1', 'caption' => 'Our own repost, very disappointed', 'timestamp' => '2026-12-16T05:30:00+0000', 'username' => 'acmelending'],
            ['caption' => 'No ID, very disappointed', 'timestamp' => '2026-12-16T05:30:00+0000', 'username' => 'ravi'],
        ]]),
    ]);

    expect(importMetaComments($this->instagram))->toBe(1)
        ->and(ReputationItem::query()->sole())->external_id->toBe('THEIRS')->author_name->toBeNull();
});

it('follows the cursor of posts that tag the account while Meta gives one, past pages left empty by its filter', function () {
    $tagPages = 0;
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001/media*' => Http::response(['data' => []]),
        'graph.facebook.com/v27.0/17841400000000001/tags*' => function () use (&$tagPages) {
            $tagPages++;

            return Http::response(match ($tagPages) {
                1 => ['data' => [['id' => 'T1', 'caption' => 'Very disappointed', 'timestamp' => '2026-12-16T05:30:00+0000', 'username' => 'ravi']], 'paging' => ['cursors' => ['after' => 'tags-2']]],
                2 => ['data' => [], 'paging' => ['cursors' => ['after' => 'tags-3']]],
                3 => ['data' => [['id' => 'T3', 'caption' => 'Very disappointed', 'timestamp' => '2026-12-16T05:30:00+0000', 'username' => 'ravi']]],
            });
        },
    ]);

    expect(importMetaComments($this->instagram))->toBe(2)
        ->and($tagPages)->toBe(3);
});

it('stops at a page whose cursor is empty, even with a next link', function () {
    Http::fake(['graph.facebook.com/v27.0/104857600000001/feed*' => Http::response(['data' => [], 'paging' => ['cursors' => ['after' => ''], 'next' => 'https://graph.facebook.com/next']])]);

    expect(importMetaComments($this->facebook))->toBe(0);
    Http::assertSentCount(1);
});

it('reads at most four pages of posts that tag the account', function () {
    $tagPages = 0;
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001/media*' => Http::response(['data' => []]),
        'graph.facebook.com/v27.0/17841400000000001/tags*' => function () use (&$tagPages) {
            $tagPages++;

            return Http::response(['data' => [['id' => 'T'.$tagPages, 'caption' => 'Very disappointed', 'timestamp' => '2026-12-16T05:30:00+0000', 'username' => 'ravi']], 'paging' => ['cursors' => ['after' => 'tags-'.($tagPages + 1)]]]);
        },
    ]);

    expect(importMetaComments($this->instagram))->toBe(4)
        ->and($tagPages)->toBe(4);
});

it('follows Meta\'s pages of Instagram media and comments, up to a limit', function () {
    $mediaPages = 0;
    $commentPages = 0;
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001/media*' => function (Request $request) use (&$mediaPages) {
            $mediaPages++;

            return Http::response(isset($request['after'])
                ? ['data' => [['id' => 'M2', 'timestamp' => '2026-12-10T05:30:00+0000', 'comments_count' => 1]]]
                : ['data' => [['id' => 'M1', 'timestamp' => '2026-12-16T05:30:00+0000', 'comments_count' => 900]], 'paging' => ['cursors' => ['after' => 'media-2'], 'next' => 'https://graph.facebook.com/next']]);
        },
        'graph.facebook.com/v27.0/M1/comments*' => function () use (&$commentPages) {
            $commentPages++;

            return Http::response(['data' => [['id' => 'M1_C'.$commentPages, 'text' => 'Terrible', 'timestamp' => '2026-12-16T06:00:00+0000', 'username' => 'ravi']], 'paging' => ['cursors' => ['after' => 'c-'.($commentPages + 1)], 'next' => 'https://graph.facebook.com/next']]);
        },
        'graph.facebook.com/v27.0/M2/comments*' => Http::response(['data' => [['id' => 'M2_C1', 'text' => 'Terrible', 'timestamp' => '2026-12-10T06:00:00+0000', 'username' => 'ravi']]]),
        'graph.facebook.com/v27.0/17841400000000001/tags*' => Http::response(['data' => []]),
    ]);

    expect(importMetaComments($this->instagram))->toBe(21)
        ->and($mediaPages)->toBe(2)
        ->and($commentPages)->toBe(20);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'M1/comments') && ($request['after'] ?? null) === 'c-20');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '17841400000000001/media') && ($request['after'] ?? null) === 'media-2');
});

it('keeps the reason and raises an alert when Meta refuses, and clears both once it reads again', function (int $status, ?array $body, string $error) {
    Http::fake(['graph.facebook.com/*' => Http::sequence()
        ->push($body, $status)
        ->push(['data' => []])]);

    expect(importMetaComments($this->facebook))->toBeNull()
        ->and($this->facebook->fresh())->meta_last_error->toBe($error)->meta_imported_at->toBeNull()
        ->and(Alert::query()->sole())
        ->key->toBe('meta.comments.'.$this->facebook->getKey())
        ->severity->toBe(AlertSeverity::Warning)
        ->integration->toBe(Integration::Meta)
        ->title->toBe('Comments were not read from Meta')
        ->message->toBe('Acme on Facebook: '.$error)
        ->context->toBe(['reputation_source' => $this->facebook->getKey()]);

    expect(importMetaComments($this->facebook))->toBe(0)
        ->and($this->facebook->fresh())->meta_last_error->toBeNull()->meta_imported_at->toEqual(now())
        ->and(Alert::query()->sole())->status->toBe(AlertStatus::Resolved);
})->with([
    'access withdrawn' => [400, metaGraphError(200, 'Permissions error'), 'Meta refused FLI\'s access to Acme Lending (Meta answered 400: Permissions error). Reading comments needs the Page connected with pages_read_user_content, or instagram_manage_comments for Instagram: connect it again under Integrations → Meta connections.'],
    'token expired' => [400, metaGraphError(190, 'Error validating access token'), 'Meta refused FLI\'s access to Acme Lending (Meta answered 400: Error validating access token). Reading comments needs the Page connected with pages_read_user_content, or instagram_manage_comments for Instagram: connect it again under Integrations → Meta connections.'],
    'too many calls to the Page' => [400, metaGraphError(80001, 'There have been too many calls to this Page account.'), 'Meta could not answer now (Meta answered 400: There have been too many calls to this Page account.). It is tried again at the next reading.'],
    'rate limited' => [400, metaGraphError(613, 'Calls to this api have exceeded the rate limit.'), 'Meta could not answer now (Meta answered 400: Calls to this api have exceeded the rate limit.). It is tried again at the next reading.'],
    'too many requests' => [429, null, 'Meta could not answer now (Meta answered 429: no message). It is tried again at the next reading.'],
    'Meta down' => [503, null, 'Meta could not answer now (Meta answered 503: no message). It is tried again at the next reading.'],
    'Meta failing' => [500, null, 'Meta could not answer now (Meta answered 500: no message). It is tried again at the next reading.'],
    'something else' => [400, metaGraphError(100, 'Unsupported get request.'), 'Meta answered 400: Unsupported get request.'],
]);

it('keeps the reason when Meta cannot be reached, and keeps what was read before the refusal', function () {
    $feed = jsonFixture('meta/page_feed');
    $feed['data'] = [$feed['data'][1], $feed['data'][0]];
    Http::fake([
        'graph.facebook.com/v27.0/104857600000001/feed*' => Http::response($feed),
        'graph.facebook.com/v27.0/104857600000001_200000000000003/comments*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    ]);

    expect(importMetaComments($this->facebook))->toBeNull()
        ->and($this->facebook->fresh()->meta_last_error)->toBe('Meta could not answer now (Could not reach Meta: cURL error 28: Operation timed out). It is tried again at the next reading.')
        ->and(ReputationItem::query()->pluck('external_id')->all())->toBe(['104857600000001_200000000000002']);
});

it('keeps at most 500 characters of the reason', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(metaGraphError(200, str_repeat('Permissions error. ', 20)), 403)]);

    importMetaComments($this->facebook);

    expect($this->facebook->fresh()->meta_last_error)
        ->toStartWith("Meta refused FLI's access to ")
        ->toHaveLength(500);
});

it('reads posts of the days set, at least one', function (int $days, string $since) {
    config(['fynnhub.meta.comment_days' => $days]);
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => []])]);

    importMetaComments($this->facebook);
    importMetaComments($this->instagram);

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '104857600000001/feed?')
        && (int) $request['since'] === CarbonImmutable::parse($since, 'UTC')->getTimestamp());
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '17841400000000001/media?')
        && (int) $request['since'] === CarbonImmutable::parse($since, 'UTC')->getTimestamp());
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '17841400000000001/tags?')
        && $request['posted_after'] === CarbonImmutable::parse($since, 'UTC')->toIso8601String());
})->with([
    'three days' => [3, '2026-12-14 05:30'],
    'none set' => [0, '2026-12-16 05:30'],
]);

it('reads through the connection\'s token when the Page has none of its own', function () {
    $this->page->forceFill(['page_access_token' => null])->save();
    $this->page->connection->forceFill(['access_token' => 'EAAPusertoken'])->save();
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => []])]);

    expect(importMetaComments($this->facebook))->toBe(0);

    Http::assertSent(fn (Request $request): bool => $request['access_token'] === 'EAAPusertoken'
        && $request['appsecret_proof'] === hash_hmac('sha256', 'EAAPusertoken', 'meta-app-secret'));
});

it('reads nothing for a source not read from Meta or switched off', function () {
    $notConnected = ReputationSource::factory()->create(['platform' => ReputationPlatform::Facebook, 'name' => 'Not connected']);
    $switchedOff = ReputationSource::factory()->metaComments($this->page)->create(['name' => 'Switched off', 'is_active' => false]);
    $google = ReputationSource::factory()->metaComments($this->page, ReputationPlatform::Google)->create(['name' => 'Google']);

    expect(importMetaComments($notConnected))->toBeNull()
        ->and(importMetaComments($switchedOff))->toBeNull()
        ->and(importMetaComments($google))->toBeNull();
    Http::assertNothingSent();
    expect(Alert::query()->count())->toBe(0);
});

it('says why it cannot read a source whose Page is not connected any more, or when Meta is not set up', function (Closure $breakIt, string $error) {
    $breakIt($this->page);

    expect(importMetaComments($this->facebook))->toBeNull()
        ->and($this->facebook->fresh()->meta_last_error)->toBe($error);
    Http::assertNothingSent();
})->with([
    'Page switched off' => [fn (MetaPage $page) => $page->forceFill(['is_active' => false])->save(), 'Acme Lending is not connected any more: connect it again under Integrations → Meta connections.'],
    'no token left' => [function (MetaPage $page) {
        $page->connection->forceFill(['access_token' => ''])->save();
        $page->forceFill(['page_access_token' => null])->save();
    }, 'Acme Lending is not connected any more: connect it again under Integrations → Meta connections.'],
    'Meta not configured' => [fn () => config(['fynnhub.meta.app_secret' => null]), 'Meta is not configured (META_APP_ID, META_APP_SECRET).'],
]);

it('reads a source through one of the client\'s Pages from now on, after checking that Meta lets FLI read it', function () {
    Queue::fake();
    $source = ReputationSource::factory()->create(['platform' => ReputationPlatform::Instagram, 'name' => 'Instagram', 'workspace_id' => $this->page->workspace_id]);
    $source->forceFill(['meta_last_error' => 'An old problem'])->save();
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => []])]);

    app(MetaComments::class)->connect($source, $this->page->getKey());

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/17841400000000001/media?')
        && (int) $request['since'] === CarbonImmutable::parse('2026-12-16 05:30', 'UTC')->getTimestamp());
    expect($source->fresh())->meta_page_id->toBe($this->page->getKey())->meta_last_error->toBeNull()->meta_imported_at->toBeNull();
    Queue::assertPushed(ImportMetaComments::class, fn (ImportMetaComments $job): bool => $job->sourceId === $source->getKey() && $job->queue === 'sync');
});

it('reads the source at once only after the connection is saved', function () {
    answerFacebookFeed();

    expect(fn () => DB::transaction(function () {
        app(MetaComments::class)->connect($this->facebook->fresh(), $this->page->getKey());

        throw new RuntimeException('Rolled back');
    }))->toThrow(RuntimeException::class, 'Rolled back');

    Http::assertSentCount(1);

    app(MetaComments::class)->connect($this->facebook->fresh(), $this->page->getKey());

    expect(ReputationItem::query()->where('reputation_source_id', $this->facebook->getKey())->count())->toBe(3);
});

it('checks a Facebook source against the Page\'s feed, and keeps the last reading when the Page stays the same', function () {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(['data' => []])]);
    $this->facebook->forceFill(['meta_imported_at' => now()->subHour()])->save();
    $other = MetaPage::factory()->create(['workspace_id' => $this->page->workspace_id, 'page_id' => '104857600000002', 'name' => 'Acme Pune']);

    app(MetaComments::class)->connect($this->facebook->fresh(), $this->page->getKey());

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/v27.0/104857600000001/feed?'));
    expect($this->facebook->fresh()->meta_imported_at)->toEqual(now()->subHour());

    app(MetaComments::class)->connect($this->facebook->fresh(), $other->getKey());

    expect($this->facebook->fresh())->meta_page_id->toBe($other->getKey())->meta_imported_at->toBeNull();
});

it('refuses to read a source through a Page it cannot use', function (Closure $arrange, string $error) {
    Queue::fake();
    Http::fake(['graph.facebook.com/*' => Http::response(metaGraphError(200, 'Permissions error'), 403)]);
    [$source, $pageId] = $arrange($this->page, $this->facebook);

    try {
        app(MetaComments::class)->connect($source, $pageId);
        $this->fail('The Page was accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['meta_page_id'][0])->toStartWith($error);
    }

    Queue::assertNothingPushed();
})->with([
    'a Google source' => [fn (MetaPage $page) => [ReputationSource::factory()->create(['name' => 'Google']), $page->getKey()], 'Only a Facebook or Instagram source can read comments from Meta.'],
    'switched off' => [fn (MetaPage $page) => [ReputationSource::factory()->create(['platform' => ReputationPlatform::Facebook, 'name' => 'Off', 'is_active' => false]), $page->getKey()], 'This source is switched off.'],
    'no Page' => [fn (MetaPage $page, ReputationSource $source) => [$source, null], 'Choose a connected Meta Page of this client.'],
    'another client\'s Page' => [function (MetaPage $page, ReputationSource $source) {
        $otherClient = app(WorkspaceManager::class)->create(TenantContext::organization(), ['name' => 'Bright Homes']);

        return [$source, MetaPage::factory()->create(['workspace_id' => $otherClient->getKey(), 'page_id' => '104857600000009'])->getKey()];
    }, 'Choose a connected Meta Page of this client.'],
    'a Page switched off' => [function (MetaPage $page, ReputationSource $source) {
        $page->forceFill(['is_active' => false])->save();

        return [$source, $page->getKey()];
    }, 'Acme Lending is not connected any more: connect it again under Integrations → Meta connections.'],
    'a Page with no token left' => [function (MetaPage $page, ReputationSource $source) {
        $page->connection->forceFill(['access_token' => ''])->save();
        $page->forceFill(['page_access_token' => null])->save();

        return [$source, $page->getKey()];
    }, 'Acme Lending is not connected any more: connect it again under Integrations → Meta connections.'],
    'Instagram without a linked account' => [function (MetaPage $page, ReputationSource $source) {
        $page->forceFill(['instagram_account_id' => null])->save();

        return [ReputationSource::factory()->create(['platform' => ReputationPlatform::Instagram, 'name' => 'Insta']), $page->getKey()];
    }, 'Acme Lending has no linked Instagram professional account.'],
    'Meta not configured' => [function (MetaPage $page, ReputationSource $source) {
        config(['fynnhub.meta.app_id' => null]);

        return [$source, $page->getKey()];
    }, 'Meta is not configured (META_APP_ID, META_APP_SECRET).'],
    'Meta refuses' => [fn (MetaPage $page, ReputationSource $source) => [$source, $page->getKey()], 'Meta refused FLI\'s access to Acme Lending (Meta answered 403: Permissions error). Reading comments needs the Page connected with pages_read_user_content'],
]);

it('says Meta could not answer when connecting, without promising another try', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(metaGraphError(613, 'Calls to this api have exceeded the rate limit.'), 400)]);

    expect(fn () => app(MetaComments::class)->connect($this->facebook, $this->page->getKey()))
        ->toThrow(ValidationException::class, 'Meta could not answer now (Meta answered 400: Calls to this api have exceeded the rate limit.). Try again in a few minutes.');
});

it('stops reading a source from Meta and keeps what was read', function () {
    $item = ReputationItem::factory()->for($this->facebook, 'source')->create(['workspace_id' => $this->facebook->workspace_id]);
    $this->facebook->forceFill(['meta_last_error' => 'Refused'])->save();
    app(AlertManager::class)->raise('meta.comments.'.$this->facebook->getKey(), AlertSeverity::Warning, 'Comments were not read from Meta');

    app(MetaComments::class)->disconnect($this->facebook->fresh());

    expect($this->facebook->fresh())->meta_page_id->toBeNull()->meta_last_error->toBeNull()
        ->and($item->fresh())->not->toBeNull()
        ->and(Alert::query()->sole()->status)->toBe(AlertStatus::Resolved);
});

it('posts the approved reply under a Facebook comment as the Page and records it', function () {
    $user = User::factory()->create();
    $item = approvedMetaComment($this->facebook, ReplyTarget::FacebookComment);
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '200000000000003_500000000000009'])]);

    app(MetaComments::class)->reply($item, $user);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://graph.facebook.com/v27.0/200000000000003_500000000000002/comments'
        && $request['message'] === 'We are sorry. We will call you today.'
        && $request['access_token'] === 'EAAPpagetoken'
        && $request['appsecret_proof'] === hash_hmac('sha256', 'EAAPpagetoken', 'meta-app-secret'));
    expect($item->fresh())
        ->status->toBe(ReputationStatus::Responded)
        ->reply->toBe('We are sorry. We will call you today.')
        ->responded_at->toEqual(now())
        ->responded_by_user_id->toBe($user->getKey())
        ->and(HttpCallLog::query()->sole()->operation)->toBe('comment_reply')
        ->and(AuditLog::query()->where('action', 'reputation.responded')->sole()->description)->toBe('Reply posted');
});

it('posts the approved reply under an Instagram comment as the account', function () {
    $item = approvedMetaComment($this->instagram, ReplyTarget::InstagramComment, '17850000000000003');
    Http::fake(['graph.facebook.com/*' => Http::response(['id' => '17850000000000010'])]);

    app(MetaComments::class)->reply($item, User::factory()->create());

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://graph.facebook.com/v27.0/17850000000000003/replies'
        && $request['message'] === 'We are sorry. We will call you today.');
    expect($item->fresh()->status)->toBe(ReputationStatus::Responded)
        ->and(HttpCallLog::query()->sole()->operation)->toBe('instagram_comment_reply');
});

it('refuses to post a reply FLI cannot post', function (Closure $arrange, string $error) {
    $item = $arrange(approvedMetaComment($this->facebook, ReplyTarget::FacebookComment));

    try {
        app(MetaComments::class)->reply($item->fresh(), User::factory()->create());
        $this->fail('The reply was posted.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['reply'][0])->toStartWith($error);
    }

    Http::assertNothingSent();
})->with([
    'a post tagging the Page' => [fn (ReputationItem $item) => tap($item, fn () => $item->forceFill(['reply_target' => null, 'channel' => MetaComments::ChannelPagePosts])->save()), 'This was not read from a Facebook or Instagram comment: post the reply on the platform and record it.'],
    'a source no longer read from Meta' => [fn (ReputationItem $item) => tap($item, fn () => $item->source->forceFill(['meta_page_id' => null])->save()), 'This was not read from a Facebook or Instagram comment'],
    'no comment ID' => [fn (ReputationItem $item) => tap($item, fn () => $item->forceFill(['external_id' => null])->save()), 'This was not read from a Facebook or Instagram comment'],
    'not approved' => [fn (ReputationItem $item) => tap($item, fn () => $item->forceFill(['status' => ReputationStatus::Drafted])->save()), 'Approve the reply before posting it.'],
    'already posted' => [fn (ReputationItem $item) => tap($item, fn () => $item->forceFill(['status' => ReputationStatus::Responded])->save()), 'Approve the reply before posting it.'],
    'being posted by someone else' => [function (ReputationItem $item) {
        Cache::lock('reputation.reply.'.$item->getKey(), 60)->get();

        return $item;
    }, 'This reply is being posted already.'],
    'the Page switched off' => [fn (ReputationItem $item) => tap($item, fn () => $item->source->metaPage->forceFill(['is_active' => false])->save()), 'Acme Lending is not connected any more'],
    'the Page with no token left' => [function (ReputationItem $item) {
        $item->source->metaPage->connection->forceFill(['access_token' => ''])->save();
        $item->source->metaPage->forceFill(['page_access_token' => null])->save();

        return $item;
    }, 'Acme Lending is not connected any more'],
    'Meta not configured' => [fn (ReputationItem $item) => tap($item, fn () => config(['fynnhub.meta.app_id' => null])), 'Meta is not configured (META_APP_ID, META_APP_SECRET).'],
]);

it('says why Meta did not take the reply, and leaves it to post again only when it surely was not posted', function (int $status, ?array $body, string $error) {
    $item = approvedMetaComment($this->instagram, ReplyTarget::InstagramComment, '17850000000000003');
    Http::fake(['graph.facebook.com/*' => Http::response($body, $status)]);

    expect(fn () => app(MetaComments::class)->reply($item, User::factory()->create()))->toThrow(ValidationException::class, $error);
    expect($item->fresh()->status)->toBe(ReputationStatus::Approved)
        ->and(Cache::lock('reputation.reply.'.$item->getKey(), 60)->get())->toBeTrue();
})->with([
    'no answer' => [502, null, 'Meta did not answer (Meta answered 502: no message). The reply may have been posted: look under the comment on Instagram before posting again. FLI also finds a reply posted there at its next reading.'],
    'access withdrawn' => [400, metaGraphError(10, 'Application does not have permission for this action'), 'Meta refused FLI\'s access to Acme Lending (Meta answered 400: Application does not have permission for this action). Replying needs the Page connected with instagram_manage_comments under Integrations → Meta connections.'],
    'rate limited' => [400, metaGraphError(4, 'Application request limit reached'), 'Meta is limiting calls now (Meta answered 400: Application request limit reached). Try again in a few minutes.'],
    'too many requests' => [429, null, 'Meta is limiting calls now (Meta answered 429: no message). Try again in a few minutes.'],
    'comment gone' => [400, metaGraphError(100, 'Object with ID \'17850000000000003\' does not exist'), 'Instagram has no such comment any more, or it cannot be answered (Meta answered 400: Object with ID \'17850000000000003\' does not exist).'],
    'something else' => [400, metaGraphError(368, 'The action attempted has been deemed abusive'), 'Meta answered 400: The action attempted has been deemed abusive'],
]);

it('does not post a reply someone else posted meanwhile', function () {
    $item = approvedMetaComment($this->facebook, ReplyTarget::FacebookComment);
    ReputationItem::query()->whereKey($item->getKey())->update(['status' => ReputationStatus::Responded]);

    expect(fn () => app(MetaComments::class)->reply($item, User::factory()->create()))->toThrow(ValidationException::class, 'Approve the reply before posting it.');
    Http::assertNothingSent();
});

it('says replying to a Facebook comment needs the engagement permission', function () {
    $item = approvedMetaComment($this->facebook, ReplyTarget::FacebookComment);
    Http::fake(['graph.facebook.com/*' => Http::response(metaGraphError(200, 'Permissions error'), 403)]);

    expect(fn () => app(MetaComments::class)->reply($item, User::factory()->create()))
        ->toThrow(ValidationException::class, 'Replying needs the Page connected with pages_manage_engagement under Integrations → Meta connections.');
});

it('says when Meta could not be reached while posting the reply', function () {
    $item = approvedMetaComment($this->facebook, ReplyTarget::FacebookComment);
    Http::fake(['graph.facebook.com/*' => fn () => throw new ConnectionException('cURL error 28: Operation timed out')]);

    expect(fn () => app(MetaComments::class)->reply($item, User::factory()->create()))
        ->toThrow(ValidationException::class, 'Meta did not answer (Could not reach Meta: cURL error 28: Operation timed out). The reply may have been posted: look under the comment on Facebook before posting again.');
});

it('reads every connected Facebook and Instagram source of organisations whose plan has reviews, each hour', function () {
    answerFacebookFeed();
    ReputationSource::factory()->create(['platform' => ReputationPlatform::Facebook, 'name' => 'Not connected']);
    ReputationSource::factory()->metaComments($this->page)->create(['name' => 'Switched off', 'is_active' => false]);
    ReputationSource::factory()->metaComments($this->page, ReputationPlatform::Google)->create(['name' => 'Moved to Google']);
    $this->instagram->forceFill(['meta_page_id' => null])->save();
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, function () use ($trial) {
        $page = MetaPage::factory()->create(['workspace_id' => app(WorkspaceManager::class)->defaultFor($trial)->getKey(), 'page_id' => '104857600000077']);
        ReputationSource::factory()->metaComments($page)->create(['name' => 'Trial client']);
    });

    $this->artisan('fynnhub:meta-comments')
        ->expectsOutputToContain('Acme on Facebook: 3 new comments and mentions.')
        ->doesntExpectOutputToContain('Trial client')
        ->doesntExpectOutputToContain('Switched off')
        ->doesntExpectOutputToContain('Not connected')
        ->doesntExpectOutputToContain('Moved to Google')
        ->doesntExpectOutputToContain('Acme on Instagram')
        ->assertSuccessful();

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '104857600000077'));
});

it('says which source Meta refused and reads the others', function () {
    Http::fake([
        'graph.facebook.com/v27.0/17841400000000001/*' => Http::response(metaGraphError(190, 'Error validating access token'), 400),
        'graph.facebook.com/v27.0/104857600000001/feed*' => Http::response(['data' => []]),
    ]);

    $this->artisan('fynnhub:meta-comments')
        ->expectsOutputToContain("Acme on Instagram: Meta refused FLI's access to Acme Lending (Meta answered 400: Error validating access token).")
        ->expectsOutputToContain('Acme on Facebook: 0 new comments and mentions.')
        ->assertSuccessful();
});

it('reads nothing when Meta is not configured', function () {
    config(['fynnhub.meta.app_id' => null]);

    $this->artisan('fynnhub:meta-comments')->expectsOutputToContain('Meta is not configured; nothing to read.')->assertSuccessful();
    Http::assertNothingSent();
});

it('reads each source once at a time, while other sources go ahead', function () {
    Queue::fake();

    ImportMetaComments::dispatch($this->facebook->getKey());
    ImportMetaComments::dispatch($this->facebook->getKey());
    ImportMetaComments::dispatch($this->instagram->getKey());

    Queue::assertPushed(ImportMetaComments::class, 2);
});

it('reads the source in its own organisation when the job runs', function () {
    answerFacebookFeed();
    $other = Organization::factory()->create();

    TenantContext::run($other, function () {
        Bus::dispatchSync(new ImportMetaComments($this->facebook->getKey()));
        Bus::dispatchSync(new ImportMetaComments(999999));
    });

    expect(ReputationItem::query()->count())->toBe(3);
});
