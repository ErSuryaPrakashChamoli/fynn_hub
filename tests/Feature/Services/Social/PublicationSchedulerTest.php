<?php

use App\Enums\AssetScanStatus;
use App\Enums\ContentStage;
use App\Enums\PublicationMode;
use App\Enums\PublicationStatus;
use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Models\Asset;
use App\Models\AssetVersion;
use App\Models\ContentItem;
use App\Models\ContentVariant;
use App\Models\MetaPage;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Platform\WorkspaceManager;
use App\Services\Social\PublicationScheduler;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->admin()->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->scheduler = app(PublicationScheduler::class);
    $this->item = ContentItem::factory()->stage(ContentStage::Approved)->create([
        'workspace_id' => $this->workspace->id,
        'current_version' => 2,
        'body' => 'Home loan rates from 8.35%',
    ]);
});

/**
 * An account of the test workspace posted through the client's Meta Page.
 */
function metaAccount(SocialPlatform $platform, array $attributes = []): SocialAccount
{
    $page = MetaPage::factory()->create(['workspace_id' => test()->workspace->id, 'instagram_account_id' => '1784']);

    return SocialAccount::factory()->create([
        'workspace_id' => test()->workspace->id,
        'platform' => $platform,
        'publisher' => PublisherKind::MetaGraph,
        'meta_page_id' => $page->id,
        ...$attributes,
    ]);
}

function cleanImage(): Asset
{
    return Asset::factory()->withVersion()->create(['workspace_id' => test()->workspace->id]);
}

/**
 * A clean video of the test workspace, as probed.
 */
function cleanVideo(int $durationMs): Asset
{
    $asset = Asset::factory()->create(['workspace_id' => test()->workspace->id]);
    $version = AssetVersion::factory()->create(['asset_id' => $asset->id, 'mime_type' => 'video/mp4', 'duration_ms' => $durationMs]);
    $asset->forceFill(['current_version_id' => $version->id])->save();

    return $asset;
}

it('schedules approved content on an account with the approved copy and its own adaptation', function () {
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::LinkedIn]);
    $asset = cleanImage();

    $publication = $this->scheduler->schedule($this->item, $account, now()->addDay(), ['body' => 'Rates from 8.35% — apply today', 'asset_ids' => [$asset->id], 'link_url' => 'https://fynnedge.com/loans'], $this->user);

    expect($publication)
        ->status->toBe(PublicationStatus::Scheduled)
        ->mode->toBe(PublicationMode::Manual)
        ->content_version->toBe(2)
        ->payload->toBe(['text' => 'Rates from 8.35% — apply today', 'asset_ids' => [$asset->id], 'link_url' => 'https://fynnedge.com/loans'])
        ->and(ContentVariant::query()->sole())
        ->body->toBe('Rates from 8.35% — apply today')
        ->asset_ids->toBe([$asset->id]);
});

it('uses the approved copy and assets when the account has no adaptation', function () {
    $asset = cleanImage();
    $this->item->update(['asset_ids' => [$asset->id]]);
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id]);

    $publication = $this->scheduler->schedule($this->item, $account, now()->addHour(), [], $this->user);

    expect($publication->payload)->toBe(['text' => 'Home loan rates from 8.35%', 'asset_ids' => [$asset->id], 'link_url' => null])
        ->and(ContentVariant::query()->sole()->body)->toBeNull();
});

it('posts automatically only what the publisher supports', function (SocialPlatform $platform, string $media, PublicationMode $mode) {
    $assets = match ($media) {
        'none' => [],
        'image' => [cleanImage()->id],
        'video' => [cleanVideo(20_000)->id],
        'two images' => [cleanImage()->id, cleanImage()->id],
    };

    $publication = $this->scheduler->schedule($this->item, metaAccount($platform), now()->addHour(), ['asset_ids' => $assets], $this->user);

    expect($publication->mode)->toBe($mode);
})->with([
    'facebook text' => [SocialPlatform::Facebook, 'none', PublicationMode::Automatic],
    'facebook photo' => [SocialPlatform::Facebook, 'image', PublicationMode::Automatic],
    'facebook album' => [SocialPlatform::Facebook, 'two images', PublicationMode::Manual],
    'instagram photo' => [SocialPlatform::Instagram, 'image', PublicationMode::Automatic],
    'instagram video' => [SocialPlatform::Instagram, 'video', PublicationMode::Manual],
]);

it('refuses what cannot be posted', function (Closure $arrange, string $field) {
    [$item, $account, $variant] = $arrange();

    expect(fn () => $this->scheduler->schedule($item, $account, now()->addHour(), $variant, $this->user))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey($field));

    expect(Publication::query()->count())->toBe(0);
})->with([
    'content not approved yet' => [fn () => [ContentItem::factory()->stage(ContentStage::ClientReview)->create(['workspace_id' => test()->workspace->id, 'body' => 'Draft']), SocialAccount::factory()->create(['workspace_id' => test()->workspace->id, 'platform' => SocialPlatform::LinkedIn]), []], 'content'],
    'another client\'s account' => [fn () => [test()->item, SocialAccount::factory()->create(['workspace_id' => Workspace::factory()->create()->id]), []], 'social_account_id'],
    'account that needs attention' => [fn () => [test()->item, SocialAccount::factory()->create(['workspace_id' => test()->workspace->id, 'status' => SocialAccountStatus::NeedsAttention]), []], 'social_account_id'],
    'caption over the platform limit' => [fn () => [test()->item, SocialAccount::factory()->create(['workspace_id' => test()->workspace->id, 'platform' => SocialPlatform::X]), ['body' => str_repeat('a', 281)]], 'content'],
    'instagram without media' => [fn () => [test()->item, SocialAccount::factory()->create(['workspace_id' => test()->workspace->id, 'platform' => SocialPlatform::Instagram]), []], 'content'],
    'quarantined asset' => [fn () => [test()->item, SocialAccount::factory()->create(['workspace_id' => test()->workspace->id]), ['asset_ids' => [Asset::factory()->withVersion(AssetScanStatus::Pending)->create(['workspace_id' => test()->workspace->id])->id]]], 'asset_ids'],
    'another client\'s asset' => [fn () => [test()->item, SocialAccount::factory()->create(['workspace_id' => test()->workspace->id]), ['asset_ids' => [Asset::factory()->withVersion()->create(['workspace_id' => Workspace::factory()->create()->id])->id]]], 'asset_ids'],
    'video longer than the platform allows' => [fn () => [test()->item, SocialAccount::factory()->create(['workspace_id' => test()->workspace->id, 'platform' => SocialPlatform::Instagram]), ['asset_ids' => [cleanVideo(901_000)->id]]], 'content'],
]);

it('schedules a version on an account once, and again after the post is cancelled', function () {
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->item->update(['asset_ids' => [cleanImage()->id]]);
    $first = $this->scheduler->schedule($this->item, $account, now()->addHour(), [], $this->user);

    expect(fn () => $this->scheduler->schedule($this->item, $account, now()->addDays(2), [], $this->user))->toThrow(ValidationException::class);

    $first->update(['status' => PublicationStatus::Cancelled]);

    expect($this->scheduler->schedule($this->item, $account, now()->addDays(2), [], $this->user)->status)->toBe(PublicationStatus::Scheduled);
});

it('keeps an account within its daily limit, counted by the organization\'s day', function () {
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::LinkedIn, 'daily_limit' => 1]);
    $other = ContentItem::factory()->stage(ContentStage::Approved)->create(['workspace_id' => $this->workspace->id, 'current_version' => 1, 'body' => 'Second post']);
    $morning = now('Asia/Kolkata')->addDay()->setTime(4, 0)->utc();
    $this->scheduler->schedule($this->item, $account, $morning, [], $this->user);

    expect(fn () => $this->scheduler->schedule($other, $account, $morning->copy()->addHours(19), [], $this->user))
        ->toThrow(ValidationException::class, 'daily limit');

    expect($this->scheduler->schedule($other, $account, $morning->copy()->addHours(21), [], $this->user)->status)->toBe(PublicationStatus::Scheduled);
});
