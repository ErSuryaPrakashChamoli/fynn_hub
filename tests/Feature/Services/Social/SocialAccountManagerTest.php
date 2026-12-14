<?php

use App\Enums\AlertStatus;
use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Models\Alert;
use App\Models\MetaPage;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Platform\WorkspaceManager;
use App\Services\Social\SocialAccountManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    config(['fynnhub.meta.app_id' => '1234', 'fynnhub.meta.app_secret' => 'meta-app-secret']);
    $this->user = User::factory()->admin()->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->manager = app(SocialAccountManager::class);
});

/**
 * Meta answers the Page lookup and reports the token's permissions.
 *
 * @param  list<string>  $scopes
 */
function metaGrants(array $scopes): void
{
    Http::fake([
        'graph.facebook.com/*/debug_token*' => Http::response(['data' => ['is_valid' => true, 'scopes' => $scopes, 'expires_at' => 0]]),
        'graph.facebook.com/*' => Http::response(['id' => '555', 'name' => 'Acme']),
    ]);
}

it('adds an account posted by hand, with its platform\'s limits', function () {
    Http::fake();

    $account = $this->manager->create(['workspace_id' => $this->workspace->id, 'platform' => 'linkedin', 'name' => 'Acme LinkedIn'], $this->user);

    expect($account)
        ->status->toBe(SocialAccountStatus::Active)
        ->publisher->toBe(PublisherKind::Manual)
        ->capabilities->toMatchArray(['caption_limit' => 3000, 'automatic' => []]);
    Http::assertNothingSent();
});

it('connects a Facebook Page that can publish', function () {
    metaGrants(['pages_manage_posts', 'pages_read_engagement', 'pages_show_list']);
    $page = MetaPage::factory()->create(['workspace_id' => $this->workspace->id, 'page_id' => '555']);

    $account = $this->manager->create(['workspace_id' => $this->workspace->id, 'platform' => 'facebook', 'publisher' => 'meta_graph', 'meta_page_id' => $page->id, 'name' => 'Acme Page'], $this->user);

    expect($account)
        ->status->toBe(SocialAccountStatus::Active)
        ->external_id->toBe('555')
        ->scopes->toContain('pages_manage_posts')
        ->capabilities->toMatchArray(['automatic' => ['text', 'link', 'single_image']]);
});

it('refuses an automatic account without a usable Page of the client', function (Closure $page, string $platform) {
    Http::fake();

    expect(fn () => $this->manager->create(['workspace_id' => $this->workspace->id, 'platform' => $platform, 'publisher' => 'meta_graph', 'meta_page_id' => $page()->id, 'name' => 'Acme'], $this->user))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey('meta_page_id'));
})->with([
    'another client\'s Page' => [fn () => MetaPage::factory()->create(['workspace_id' => Workspace::factory()->create()->id]), 'facebook'],
    'Instagram without a linked account' => [fn () => MetaPage::factory()->create(['workspace_id' => test()->workspace->id, 'instagram_account_id' => null]), 'instagram'],
]);

it('refuses automatic posting on a platform Meta does not publish to', function () {
    expect(fn () => $this->manager->create(['workspace_id' => $this->workspace->id, 'platform' => 'linkedin', 'publisher' => 'meta_graph', 'name' => 'Acme'], $this->user))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors())->toHaveKey('publisher'));
});

it('flags an account whose token lacks the publishing permission, and clears it once fixed', function () {
    $granted = ['instagram_basic'];
    Http::fake([
        'graph.facebook.com/*/debug_token*' => function () use (&$granted) {
            return Http::response(['data' => ['is_valid' => true, 'scopes' => $granted, 'expires_at' => 0]]);
        },
        'graph.facebook.com/*' => Http::response(['id' => '1784', 'username' => 'acme']),
    ]);
    $page = MetaPage::factory()->create(['workspace_id' => $this->workspace->id, 'instagram_account_id' => '1784']);
    $account = $this->manager->create(['workspace_id' => $this->workspace->id, 'platform' => 'instagram', 'publisher' => 'meta_graph', 'meta_page_id' => $page->id, 'name' => 'Acme IG'], $this->user);

    expect($account)
        ->status->toBe(SocialAccountStatus::NeedsAttention)
        ->last_error->toContain('instagram_content_publish')
        ->and(Alert::query()->where('key', SocialAccountManager::alertKey($account))->sole()->status)->toBe(AlertStatus::Open);

    $granted = ['instagram_basic', 'instagram_content_publish'];

    expect($this->manager->check($account))->toBe(SocialAccountStatus::Active)
        ->and($account->fresh()->last_error)->toBeNull()
        ->and(Alert::query()->where('key', SocialAccountManager::alertKey($account))->sole()->status)->toBe(AlertStatus::Resolved);
});

it('leaves a disabled account alone when checking', function () {
    Http::fake();
    $account = $this->manager->create(['workspace_id' => $this->workspace->id, 'platform' => 'x', 'name' => 'Acme X'], $this->user);
    $this->manager->disable($account, $this->user);

    expect($this->manager->check($account->fresh()))->toBe(SocialAccountStatus::Disabled)
        ->and($account->fresh()->platform)->toBe(SocialPlatform::X);
});

it('re-checks every enabled account daily from the command', function () {
    Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 190, 'message' => 'Session has expired']], 400)]);
    $page = MetaPage::factory()->create(['workspace_id' => $this->workspace->id, 'page_id' => '555']);
    $account = SocialAccount::factory()->create(['workspace_id' => $this->workspace->id, 'platform' => SocialPlatform::Facebook, 'publisher' => PublisherKind::MetaGraph, 'meta_page_id' => $page->id]);

    $this->artisan('fynnhub:social-sync')->assertSuccessful();

    expect($account->fresh())->status->toBe(SocialAccountStatus::NeedsAttention)->last_checked_at->not->toBeNull();
});
