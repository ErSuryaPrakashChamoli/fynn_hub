<?php

use App\Enums\AlertStatus;
use App\Enums\ContentStage;
use App\Enums\InsightSource;
use App\Enums\Plan;
use App\Enums\PublicationMode;
use App\Enums\PublicationStatus;
use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Jobs\PublishContent;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\ContentItem;
use App\Models\HttpCallLog;
use App\Models\MetaPage;
use App\Models\Organization;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Models\User;
use App\Notifications\ContentNotification;
use App\Services\Platform\WorkspaceManager;
use App\Services\Social\PublishingEngine;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    Storage::disk('local')->buildTemporaryUrlsUsing(fn (string $path): string => 'https://files.example.test/'.$path.'?signature=abc');
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret']);

    $this->user = User::factory()->admin()->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->page = MetaPage::factory()->create(['workspace_id' => $this->workspace->id, 'page_id' => '555', 'instagram_account_id' => '1784']);
    $this->engine = app(PublishingEngine::class);
});

/**
 * A post claimed for publishing on a Meta account of the test workspace.
 */
function claimedPost(SocialPlatform $platform, array $assetIds = [], array $attributes = []): Publication
{
    $account = SocialAccount::factory()->create([
        'workspace_id' => test()->workspace->id,
        'platform' => $platform,
        'publisher' => PublisherKind::MetaGraph,
        'meta_page_id' => test()->page->id,
        'name' => $platform->getLabel().' page',
    ]);

    return Publication::factory()->create([
        'social_account_id' => $account->id,
        'workspace_id' => test()->workspace->id,
        'content_item_id' => ContentItem::factory()->stage(ContentStage::Approved)->create(['workspace_id' => test()->workspace->id, 'current_version' => 1])->id,
        'mode' => PublicationMode::Automatic,
        'status' => PublicationStatus::Publishing,
        'attempts' => 1,
        'last_attempt_at' => now(),
        'payload' => ['text' => 'Rates from 8.35%', 'asset_ids' => $assetIds, 'link_url' => null],
        'created_by_user_id' => test()->user->id,
        ...$attributes,
    ]);
}

it('claims each due post once and queues it', function () {
    Queue::fake();
    $due = Publication::factory()->count(2)->create(['scheduled_for' => now()->subMinute()]);
    $later = Publication::factory()->create(['scheduled_for' => now()->addHour()]);

    expect($this->engine->dispatchDue())->toBe(2)
        ->and($this->engine->dispatchDue())->toBe(0);

    Queue::assertPushed(PublishContent::class, 2);
    Queue::assertPushedOn('social', PublishContent::class);
    expect($due->map->fresh()->pluck('status')->all())->toBe([PublicationStatus::Publishing, PublicationStatus::Publishing])
        ->and($due->first()->fresh()->attempts)->toBe(1)
        ->and($later->fresh()->status)->toBe(PublicationStatus::Scheduled);
});

it('does not send a post moved to a later time after it was found due', function () {
    Queue::fake();
    $post = Publication::factory()->create(['scheduled_for' => now()->subMinute()]);
    $moved = false;
    DB::listen(function (QueryExecuted $query) use ($post, &$moved): void {
        if (! $moved && str_starts_with($query->sql, 'select') && str_contains($query->sql, '"publications"') && str_contains($query->sql, '"scheduled_for" <=')) {
            $moved = true;
            DB::table('publications')->where('id', $post->id)->update(['scheduled_for' => now()->addHour()]);
        }
    });

    expect($this->engine->dispatchDue())->toBe(0)
        ->and($post->fresh()->status)->toBe(PublicationStatus::Scheduled);
    Queue::assertNothingPushed();
});

it('queues due posts from the command only for organizations whose plan includes social publishing', function () {
    Queue::fake();
    $ours = Publication::factory()->create(['scheduled_for' => now()->subMinute()]);
    $business = Organization::factory()->plan(Plan::Business)->create();
    $theirs = TenantContext::run($business, fn () => Publication::factory()->create(['scheduled_for' => now()->subMinute()]));

    $this->artisan('fynnhub:publish-due')->assertSuccessful();

    Queue::assertPushed(PublishContent::class, fn (PublishContent $job): bool => $job->publicationId === $ours->id);
    Queue::assertPushed(PublishContent::class, 1);
    expect(TenantContext::run($business, fn () => $theirs->fresh()->status))->toBe(PublicationStatus::Scheduled);
});

it('hands a post stuck while publishing to a person instead of sending it again', function () {
    Queue::fake();
    $stuck = claimedPost(SocialPlatform::Facebook, attributes: ['last_attempt_at' => now()->subMinutes(16)]);
    $running = claimedPost(SocialPlatform::Facebook, attributes: ['last_attempt_at' => now()->subMinutes(5)]);

    $this->engine->dispatchDue();

    expect($stuck->fresh()->status)->toBe(PublicationStatus::AwaitingConfirmation)
        ->and($running->fresh()->status)->toBe(PublicationStatus::Publishing);
    Queue::assertNothingPushed();
});

it('asks a person to post by hand when the post is due', function () {
    $publication = Publication::factory()->create(['status' => PublicationStatus::Publishing, 'created_by_user_id' => $this->user->id]);

    $this->engine->publish($publication);

    expect($publication->fresh()->status)->toBe(PublicationStatus::AwaitingConfirmation);
    Notification::assertSentTo($this->user, ContentNotification::class, fn (ContentNotification $notification): bool => str_starts_with($notification->headline, 'Time to post'));
});

it('publishes text on a Facebook Page with the Page token', function () {
    Http::fake(['graph.facebook.com/*/555/feed' => Http::response(['id' => '555_901'])]);
    $publication = claimedPost(SocialPlatform::Facebook);

    $this->engine->publish($publication);

    expect($publication->fresh())
        ->status->toBe(PublicationStatus::Published)
        ->external_post_id->toBe('555_901')
        ->external_url->toBe('https://www.facebook.com/555_901')
        ->published_at->not->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request['message'] === 'Rates from 8.35%'
        && $request['access_token'] === $this->page->page_access_token
        && $request['appsecret_proof'] === hash_hmac('sha256', $this->page->page_access_token, 'meta-app-secret'));
    expect(HttpCallLog::query()->sole()->url)->not->toContain($this->page->page_access_token);
});

it('publishes a photo on Instagram through a media container, from a short-lived link', function () {
    Http::fake([
        'graph.facebook.com/*/1784/media' => Http::response(['id' => 'container-1']),
        'graph.facebook.com/*/1784/media_publish' => Http::response(['id' => 'ig-77']),
        'graph.facebook.com/*/ig-77*' => Http::response(['permalink' => 'https://www.instagram.com/p/abc/']),
    ]);
    $asset = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id]);
    $publication = claimedPost(SocialPlatform::Instagram, [$asset->id]);

    $this->engine->publish($publication);

    expect($publication->fresh())
        ->status->toBe(PublicationStatus::Published)
        ->external_post_id->toBe('ig-77')
        ->external_url->toBe('https://www.instagram.com/p/abc/');
    Http::assertSent(fn (Request $request): bool => str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/1784/media')
        && $request['image_url'] === 'https://files.example.test/'.$asset->currentVersion->path.'?signature=abc'
        && $request['caption'] === 'Rates from 8.35%');
    Http::assertSent(fn (Request $request): bool => ($request->data()['creation_id'] ?? null) === 'container-1');
    expect(HttpCallLog::query()->where('operation', 'instagram_create_media')->sole()->url)->toContain('image_url=REDACTED')->not->toContain('signature=abc');
});

it('retries a post Meta refused for now, then gives up and raises an alert', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 2, 'message' => 'Service temporarily unavailable']], 503)]);
    $asset = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id]);
    $publication = claimedPost(SocialPlatform::Instagram, [$asset->id]);

    $this->engine->publish($publication);

    expect($publication->fresh())
        ->status->toBe(PublicationStatus::Scheduled)
        ->last_error->toContain('temporarily unavailable')
        ->and($publication->fresh()->scheduled_for->diffInSeconds(now()->addMinutes(2), true))->toBeLessThan(5);

    $publication->forceFill(['status' => PublicationStatus::Publishing, 'attempts' => 3])->save();
    $this->engine->publish($publication);

    expect($publication->fresh()->status)->toBe(PublicationStatus::Failed)
        ->and(Alert::query()->where('key', PublishingEngine::alertKey($publication))->sole()->status)->toBe(AlertStatus::Open);
});

it('leaves a post whose outcome Meta did not confirm for a person to check, without sending it again', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Internal error']], 500)]);
    $publication = claimedPost(SocialPlatform::Facebook);

    $this->engine->publish($publication);

    expect($publication->fresh())
        ->status->toBe(PublicationStatus::AwaitingConfirmation)
        ->last_error->toContain('may have published it');
    Http::assertSentCount(1);
});

it('fails a post and flags the account when its access no longer works', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'Session has expired']], 400)]);
    $publication = claimedPost(SocialPlatform::Facebook);

    $this->engine->publish($publication);

    $account = $publication->socialAccount->fresh();
    expect($publication->fresh()->status)->toBe(PublicationStatus::Failed)
        ->and($account->status)->toBe(SocialAccountStatus::NeedsAttention)
        ->and(Alert::query()->where('key', 'social_account.'.$account->id)->exists())->toBeTrue()
        ->and(Alert::query()->where('key', PublishingEngine::alertKey($publication))->exists())->toBeTrue();
});

it('fails without calling Meta when the post can no longer go out as approved', function (Closure $break) {
    Http::fake();
    $asset = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id]);
    $publication = claimedPost(SocialPlatform::Instagram, [$asset->id]);
    $break($publication, $asset);

    $this->engine->publish($publication);

    expect($publication->fresh()->status)->toBe(PublicationStatus::Failed);
    Http::assertNothingSent();
})->with([
    'account disabled' => [fn (Publication $publication) => $publication->socialAccount->update(['status' => SocialAccountStatus::Disabled])],
    'account posted to by hand, disabled' => [fn (Publication $publication) => $publication->update(['mode' => PublicationMode::Manual]) && $publication->socialAccount->update(['status' => SocialAccountStatus::Disabled])],
    'asset archived' => [fn (Publication $publication, Asset $asset) => $asset->update(['archived_at' => now()])],
    'asset rights expired' => [fn (Publication $publication, Asset $asset) => $asset->update(['rights_expire_on' => today()->subDay()])],
    'Meta not configured' => [fn () => config(['fynnhub.meta.app_id' => null])],
]);

it('lets a person confirm, cancel or retry a post only from the right status', function () {
    $awaiting = Publication::factory()->create(['status' => PublicationStatus::AwaitingConfirmation]);
    $scheduled = Publication::factory()->create(['status' => PublicationStatus::Scheduled]);
    $failed = Publication::factory()->create(['status' => PublicationStatus::Failed, 'attempts' => 3, 'scheduled_for' => now()->subDay()]);

    $this->engine->confirm($awaiting, $this->user, 'https://www.instagram.com/p/xyz/');
    $this->engine->cancel($scheduled, $this->user);
    $this->engine->retry($failed, $this->user);

    expect($awaiting->fresh())->status->toBe(PublicationStatus::Published)->external_url->toBe('https://www.instagram.com/p/xyz/')->confirmed_by_user_id->toBe($this->user->id)
        ->and($scheduled->fresh()->status)->toBe(PublicationStatus::Cancelled)
        ->and($failed->fresh())->status->toBe(PublicationStatus::Scheduled)->attempts->toBe(0);

    expect(fn () => $this->engine->cancel($awaiting->fresh(), $this->user))->toThrow(ValidationException::class)
        ->and(fn () => $this->engine->markFailed($scheduled->fresh(), $this->user, 'Never posted'))->toThrow(ValidationException::class);
});

it('hands a post to a person when the publishing worker stops', function () {
    $publication = claimedPost(SocialPlatform::Facebook);

    (new PublishContent($publication->id))->failed(new RuntimeException('Worker timed out'));

    expect($publication->fresh())->status->toBe(PublicationStatus::AwaitingConfirmation)->last_error->toContain('Worker timed out');
});

it('reads today\'s figures of recent automatic posts, once a day', function () {
    Http::fake([
        'graph.facebook.com/*/555_1/insights*' => Http::sequence()
            ->push(['data' => [['name' => 'post_total_media_view_unique', 'period' => 'lifetime', 'values' => [['value' => 840]]], ['name' => 'post_media_view', 'period' => 'lifetime', 'values' => [['value' => 1210]]]]])
            ->push(['data' => [['name' => 'post_total_media_view_unique', 'period' => 'lifetime', 'values' => [['value' => 910]]], ['name' => 'post_media_view', 'period' => 'lifetime', 'values' => [['value' => 1300]]]]]),
        'graph.facebook.com/*' => Http::response(['reactions' => ['summary' => ['total_count' => 12]], 'comments' => ['summary' => ['total_count' => 3]], 'shares' => ['count' => 2]]),
    ]);
    $publication = claimedPost(SocialPlatform::Facebook, attributes: ['status' => PublicationStatus::Published, 'external_post_id' => '555_1', 'published_at' => now()->subDay()]);
    $old = claimedPost(SocialPlatform::Facebook, attributes: ['status' => PublicationStatus::Published, 'external_post_id' => '555_2', 'published_at' => now()->subDays(40)]);

    expect($this->engine->refreshInsights())->toBe(1)
        ->and($this->engine->refreshInsights())->toBe(1);

    expect($publication->insights()->sole())
        ->source->toBe(InsightSource::Synced)
        ->as_of->toDateString()->toBe(CarbonImmutable::today('Asia/Kolkata')->toDateString())
        ->reach->toBe(910)->views->toBe(1300)->likes->toBe(12)->comments->toBe(3)->shares->toBe(2)->saves->toBeNull()
        ->and($old->insights()->exists())->toBeFalse();
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '555_1/insights') && $request['metric'] === 'post_total_media_view_unique,post_media_view');
});

it('keeps the engagement counts when Meta refuses the post\'s insights, and reads Instagram reach, views, saves and shares', function () {
    Http::fake([
        'graph.facebook.com/*/555_3/insights*' => Http::response(['error' => ['code' => 10, 'message' => '(#10) Application does not have permission for this action']], 403),
        'graph.facebook.com/*/555_3*' => Http::response(['reactions' => ['summary' => ['total_count' => 7]], 'comments' => ['summary' => ['total_count' => 1]], 'shares' => ['count' => 0]]),
        'graph.facebook.com/*/1790/insights*' => Http::response(['data' => [
            ['name' => 'reach', 'period' => 'lifetime', 'values' => [['value' => 3100]]],
            ['name' => 'views', 'period' => 'lifetime', 'values' => [['value' => 4400]]],
            ['name' => 'saved', 'period' => 'lifetime', 'values' => [['value' => 25]]],
            ['name' => 'shares', 'period' => 'lifetime', 'values' => [['value' => 14]]],
        ]]),
        'graph.facebook.com/*/1790*' => Http::response(['like_count' => 230, 'comments_count' => 18]),
    ]);
    $facebook = claimedPost(SocialPlatform::Facebook, attributes: ['status' => PublicationStatus::Published, 'external_post_id' => '555_3', 'published_at' => now()->subDay()]);
    $instagram = claimedPost(SocialPlatform::Instagram, attributes: ['status' => PublicationStatus::Published, 'external_post_id' => '1790', 'published_at' => now()->subDay()]);

    expect($this->engine->refreshInsights())->toBe(2)
        ->and($facebook->insights()->sole())->likes->toBe(7)->comments->toBe(1)->shares->toBe(0)->reach->toBeNull()->views->toBeNull()
        ->and($instagram->insights()->sole())->likes->toBe(230)->comments->toBe(18)->reach->toBe(3100)->views->toBe(4400)->saves->toBe(25)->shares->toBe(14);
});

it('reads the followers of Facebook Pages and Instagram accounts posted to automatically', function () {
    Http::fake([
        'graph.facebook.com/*/555*' => Http::response(['followers_count' => 18200, 'id' => '555']),
        'graph.facebook.com/*/1784*' => Http::response(['followers_count' => 9400, 'id' => '1784']),
    ]);
    $page = claimedPost(SocialPlatform::Facebook)->socialAccount;
    $instagram = claimedPost(SocialPlatform::Instagram)->socialAccount;
    SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::LinkedIn, 'publisher' => PublisherKind::Manual]);
    SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::Facebook, 'publisher' => PublisherKind::MetaGraph, 'meta_page_id' => $this->page->id, 'status' => SocialAccountStatus::Disabled]);

    expect($this->engine->refreshFollowers())->toBe(2)
        ->and($page->latestInsight)->followers->toBe(18200)->source->toBe(InsightSource::Synced)
        ->and($instagram->latestInsight->followers)->toBe(9400);
    Http::assertSentCount(2);
});
