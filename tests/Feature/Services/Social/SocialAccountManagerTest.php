<?php

use App\Enums\AlertStatus;
use App\Enums\PublisherKind;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Enums\UserRole;
use App\Models\Alert;
use App\Models\GoogleConnection;
use App\Models\MetaPage;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Platform\WorkspaceManager;
use App\Services\Social\SocialAccountManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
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

it('connects a Google Business Profile location the Google account manages, to post to automatically', function () {
    $connection = GoogleConnection::factory()->create(['access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['reviews' => []])]);

    $account = $this->manager->create(['workspace_id' => $this->workspace->id, 'platform' => 'google_business', 'publisher' => 'google_business_profile', 'google_connection_id' => $connection->id, 'google_location' => ' accounts/1/locations/2 ', 'name' => 'Acme Pune'], $this->user);

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://mybusiness.googleapis.com/v4/accounts/1/locations/2/reviews?'));
    expect($account)
        ->status->toBe(SocialAccountStatus::Active)
        ->publisher->toBe(PublisherKind::GoogleBusinessProfile)
        ->external_id->toBe('accounts/1/locations/2')
        ->google_connection_id->toBe($connection->id)
        ->capabilities->toMatchArray(['caption_limit' => 1500, 'automatic' => ['text', 'link', 'single_image'], 'unsupported' => ['video', 'multiple_images']]);
});

it('refuses a Google Business Profile location FLI cannot post to, and adds nothing', function (array $data, Closure $user, Closure $answer, string $field, string $message) {
    Http::fake(['mybusiness.googleapis.com/*' => $answer]);
    $connection = GoogleConnection::factory()->create(['google_email' => 'posts@agency.example', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);

    expect(fn () => $this->manager->create([
        'workspace_id' => $this->workspace->id,
        'platform' => 'google_business',
        'publisher' => 'google_business_profile',
        'google_connection_id' => $connection->id,
        'google_location' => 'accounts/1/locations/2',
        'name' => 'Acme Pune',
        ...array_map(fn (mixed $value): mixed => $value instanceof Closure ? $value() : $value, $data),
    ], $user()))->toThrow(fn (ValidationException $exception) => expect($exception->errors()[$field] ?? null)->toBe([$message]));
    expect(SocialAccount::query()->count())->toBe(0);
})->with([
    'another platform' => [['platform' => 'instagram'], fn () => test()->user, fn () => Http::response([]), 'publisher', 'Only a Google Business Profile location is posted to through Google.'],
    'a member who does not manage integrations' => [[], fn () => User::factory()->role(UserRole::AccountManager)->create(), fn () => Http::response([]), 'publisher', 'Ask a member who manages integrations to connect this location: it needs a Google account.'],
    'no Google account' => [['google_connection_id' => null], fn () => test()->user, fn () => Http::response([]), 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
    'an account without Business Profile access' => [['google_connection_id' => fn () => GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'ga@agency.example'])->id], fn () => test()->user, fn () => Http::response([]), 'google_connection_id', 'ga@agency.example cannot be used for Google Business Profile: connect it again under Integrations → Google accounts with that box ticked, or choose another.'],
    'a location without its account' => [['google_location' => 'locations/2'], fn () => test()->user, fn () => Http::response([]), 'google_location', 'Choose the location from the list, or enter it as accounts/…/locations/… .'],
    'a location the account cannot manage' => [[], fn () => test()->user, fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403), 'google_location', 'The Google account posts@agency.example cannot manage the Business Profile location accounts/1/locations/2 (The caller does not have permission). Make it a manager of the profile in Google Business Profile; Google must also have approved FLI\'s access to the Business Profile APIs.'],
]);

it('flags a Google Business Profile location the account can no longer use, and clears it once fixed', function () {
    $refused = true;
    Http::fake(['mybusiness.googleapis.com/*' => function () use (&$refused) {
        return $refused ? Http::response(googleApiError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403) : Http::response(['reviews' => []]);
    }]);
    $connection = GoogleConnection::factory()->create(['access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);
    $account = SocialAccount::factory()->googleBusiness($connection)->create(['workspace_id' => $this->workspace->id]);

    expect($this->manager->check($account))->toBe(SocialAccountStatus::NeedsAttention)
        ->and($account->fresh()->last_error)->toContain('cannot manage the Business Profile location')
        ->and(Alert::query()->where('key', SocialAccountManager::alertKey($account))->sole()->status)->toBe(AlertStatus::Open);

    $refused = false;

    expect($this->manager->check($account))->toBe(SocialAccountStatus::Active)
        ->and(Alert::query()->where('key', SocialAccountManager::alertKey($account))->sole()->status)->toBe(AlertStatus::Resolved);

    $connection->forceFill(['is_active' => false, 'refresh_token' => null])->save();

    expect($this->manager->check($account->fresh()))->toBe(SocialAccountStatus::NeedsAttention)
        ->and($account->fresh()->last_error)->toBe('The Google account of this location is not connected for Google Business Profile any more: connect it again under Integrations → Google accounts.');
    Http::assertSentCount(2);
});
