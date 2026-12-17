<?php

use App\Enums\AlertStatus;
use App\Enums\ContentStage;
use App\Enums\Integration;
use App\Enums\PublicationMode;
use App\Enums\PublicationStatus;
use App\Enums\SocialAccountStatus;
use App\Enums\SocialPlatform;
use App\Models\Alert;
use App\Models\Asset;
use App\Models\ContentItem;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\Publication;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Platform\WorkspaceManager;
use App\Services\Social\Publishers\GoogleBusinessPublisher;
use App\Services\Social\Publishers\PublishResult;
use App\Services\Social\PublishingEngine;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    Notification::fake();
    Storage::fake('local');
    Storage::disk('local')->buildTemporaryUrlsUsing(fn (string $path): string => 'https://files.example.test/'.$path.'?signature=abc');
    $this->travelTo(CarbonImmutable::parse('2026-12-17 15:30', 'Asia/Kolkata'));
    config([
        'fynnhub.google.client_id' => '1234567890-fli.apps.googleusercontent.com',
        'fynnhub.google.client_secret' => 'GOCSPX-test-client-secret',
    ]);

    $this->user = User::factory()->admin()->create();
    $this->workspace = app(WorkspaceManager::class)->defaultFor($this->organization->id);
    $this->connection = GoogleConnection::factory()->create(['google_email' => 'posts@agency.example', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addHour()]);
    $this->engine = app(PublishingEngine::class);
});

/**
 * A post claimed for publishing on a Google Business Profile location of
 * the test workspace.
 *
 * @param  list<int>  $assetIds
 */
function claimedGooglePost(array $assetIds = [], ?string $link = null, ?GoogleConnection $connection = null): Publication
{
    $account = SocialAccount::factory()->googleBusiness($connection ?? test()->connection)->create(['workspace_id' => test()->workspace->id]);

    return Publication::factory()->create([
        'social_account_id' => $account->id,
        'workspace_id' => test()->workspace->id,
        'content_item_id' => ContentItem::factory()->stage(ContentStage::Approved)->create(['workspace_id' => test()->workspace->id, 'current_version' => 1])->id,
        'mode' => PublicationMode::Automatic,
        'status' => PublicationStatus::Publishing,
        'attempts' => 1,
        'last_attempt_at' => now(),
        'payload' => ['text' => 'Home loans from 8.4% this month.', 'asset_ids' => $assetIds, 'link_url' => $link],
        'created_by_user_id' => test()->user->id,
    ]);
}

it('publishes an update with a "Learn more" link and a photo to the location, as the connected Google account', function () {
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(jsonFixture('google/gbp_local_post'))]);
    $asset = Asset::factory()->withVersion()->create(['workspace_id' => $this->workspace->id]);
    $publication = claimedGooglePost([$asset->id], 'https://acme-lending.example/home-loans');

    $this->engine->publish($publication);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/111111111111111111111/locations/2222222222222222222/localPosts'
        && $request->hasHeader('Authorization', 'Bearer ya29.current')
        && $request->data() === [
            'languageCode' => 'en',
            'summary' => 'Home loans from 8.4% this month.',
            'topicType' => 'STANDARD',
            'callToAction' => ['actionType' => 'LEARN_MORE', 'url' => 'https://acme-lending.example/home-loans'],
            'media' => [['mediaFormat' => 'PHOTO', 'sourceUrl' => 'https://files.example.test/'.$asset->currentVersion->path.'?signature=abc']],
        ]);
    expect($publication->fresh())
        ->status->toBe(PublicationStatus::Published)
        ->external_post_id->toBe('accounts/111111111111111111111/locations/2222222222222222222/localPosts/7777777777777777777')
        ->external_url->toBe('https://local.google.com/place?id=1234567890&use=posts&lpsid=7777777777777777777')
        ->and(HttpCallLog::query()->sole())->integration->toBe(Integration::Google)->operation->toBe('gbp_local_post')->url->not->toContain('signature');
});

it('publishes text alone as a standard update, in the language FLI is set to', function (?string $link) {
    config(['app.locale' => 'en_IN']);
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(jsonFixture('google/gbp_local_post'))]);

    $this->engine->publish($publication = claimedGooglePost(link: $link));

    Http::assertSent(fn (Request $request): bool => $request->data() === ['languageCode' => 'en-IN', 'summary' => 'Home loans from 8.4% this month.', 'topicType' => 'STANDARD']);
    expect($publication->fresh()->status)->toBe(PublicationStatus::Published);
})->with([
    'no link' => [null],
    'an empty link' => [''],
]);

it('retries a post Google refused for now, and leaves one Google may have made for a person to check', function (Closure $answer, PublicationStatus $status, string $error) {
    Http::fake(['mybusiness.googleapis.com/*' => $answer]);
    $publication = claimedGooglePost();

    $this->engine->publish($publication);

    expect($publication->fresh())->status->toBe($status)->last_error->toBe($error)
        ->and($publication->socialAccount->fresh()->status)->toBe(SocialAccountStatus::Active)
        ->and(HttpCallLog::query()->count())->toBe(1);
})->with([
    'too many requests' => [fn () => Http::response(googleApiError(429, 'RESOURCE_EXHAUSTED', 'Quota exceeded.'), 429), PublicationStatus::Scheduled, 'Google Business Profile could not take the post now (429: Quota exceeded.). It is tried again.'],
    'a refused access token' => [fn () => Http::response(googleApiError(401, 'UNAUTHENTICATED', 'Request had invalid authentication credentials.'), 401), PublicationStatus::Scheduled, 'Google did not accept FLI\'s access for posts@agency.example (Request had invalid authentication credentials.). It is renewed on the next try.'],
    'a server error' => [fn () => Http::response(googleApiError(500, 'INTERNAL', 'Internal error encountered.'), 500), PublicationStatus::AwaitingConfirmation, 'Google did not confirm the post (500: Internal error encountered.). It may have been published: check the profile and confirm.'],
    'no answer' => [fn () => throw new ConnectionException('cURL error 28: timed out'), PublicationStatus::AwaitingConfirmation, 'Google did not confirm the post (no answer: Could not reach Google: cURL error 28: timed out). It may have been published: check the profile and confirm.'],
    'an answer without the post' => [fn () => Http::response(['state' => 'PROCESSING']), PublicationStatus::AwaitingConfirmation, 'Google accepted the post but did not say which it is: check the profile and confirm.'],
    'an answer with an empty post name' => [fn () => Http::response(['name' => '', 'state' => 'LIVE']), PublicationStatus::AwaitingConfirmation, 'Google accepted the post but did not say which it is: check the profile and confirm.'],
]);

it('fails a post Google refused, flagging the account when its access no longer works', function (Closure $answer, string $error, SocialAccountStatus $account) {
    Http::fake(['mybusiness.googleapis.com/*' => $answer]);
    $publication = claimedGooglePost();

    $this->engine->publish($publication);

    expect($publication->fresh())->status->toBe(PublicationStatus::Failed)->last_error->toBe($error)
        ->and($publication->socialAccount->fresh()->status)->toBe($account)
        ->and(Alert::query()->where('key', PublishingEngine::alertKey($publication))->sole()->status)->toBe(AlertStatus::Open);
})->with([
    'no access to the location' => [fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403), 'The Google account posts@agency.example cannot manage the Business Profile location accounts/111111111111111111111/locations/2222222222222222222 (The caller does not have permission). Make it a manager of the profile in Google Business Profile; Google must also have approved FLI\'s access to the Business Profile APIs.', SocialAccountStatus::NeedsAttention],
    'no such location' => [fn () => Http::response(googleApiError(404, 'NOT_FOUND', 'Requested entity was not found.'), 404), 'Google Business Profile has no location accounts/111111111111111111111/locations/2222222222222222222 that this account can see (Requested entity was not found.).', SocialAccountStatus::NeedsAttention],
    'a post Google refused' => [fn () => Http::response(googleApiError(400, 'INVALID_ARGUMENT', 'Request contains an invalid argument.'), 400), 'Google Business Profile refused the post (400: Request contains an invalid argument.).', SocialAccountStatus::Active],
    'a post Google rejected' => [fn () => Http::response(['name' => 'accounts/1/locations/2/localPosts/3', 'state' => 'REJECTED']), 'Google rejected the post: it breaks Google\'s content policies for Business Profile posts.', SocialAccountStatus::Active],
]);

it('fails a post when Google no longer accepts the sign-in, flagging the account, but retries one Google could not renew access for now', function (Closure $answer, PublicationStatus $status, string $error, SocialAccountStatus $account) {
    $this->connection->forceFill(['access_token_expires_at' => now()->subMinute()])->save();
    Http::fake(['oauth2.googleapis.com/token' => $answer]);
    $publication = claimedGooglePost();

    $this->engine->publish($publication);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'mybusiness.googleapis.com'));
    expect($publication->fresh())->status->toBe($status)->last_error->toBe($error)
        ->and($publication->socialAccount->fresh()->status)->toBe($account);
})->with([
    'a sign-in Google no longer accepts' => [fn () => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400), PublicationStatus::Failed, 'Google no longer accepts the sign-in of posts@agency.example. Connect it again under Integrations → Google accounts.', SocialAccountStatus::NeedsAttention],
    'Google not renewing access now' => [fn () => Http::response(['error' => 'internal_failure'], 503), PublicationStatus::Scheduled, 'Google could not renew access for posts@agency.example: internal_failure', SocialAccountStatus::Active],
]);

it('fails without calling Google when the post cannot go out through it', function (Closure $publication, string $error, SocialAccountStatus $account) {
    Http::fake();
    $publication = $publication();

    $this->engine->publish($publication);

    Http::assertNothingSent();
    expect($publication->fresh())->status->toBe(PublicationStatus::Failed)->last_error->toBe($error)
        ->and($publication->socialAccount->fresh()->status)->toBe($account);
})->with([
    'an account without Business Profile access' => [fn () => claimedGooglePost(connection: GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create()), 'The Google account of this location is not connected for Google Business Profile any more: connect it again under Integrations → Google accounts.', SocialAccountStatus::NeedsAttention],
    'a disconnected account' => [fn () => claimedGooglePost(connection: GoogleConnection::factory()->inactive()->create()), 'The Google account of this location is not connected for Google Business Profile any more: connect it again under Integrations → Google accounts.', SocialAccountStatus::NeedsAttention],
    'a photo on storage that cannot share links' => [function (): Publication {
        config(['filesystems.disks.plain' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/plain')]]);
        $asset = Asset::factory()->withVersion()->create(['workspace_id' => test()->workspace->id]);
        $asset->currentVersion->forceFill(['disk' => 'plain'])->save();

        return claimedGooglePost([$asset->id]);
    }, 'Automatic posting needs the media on storage that can share links with Google (an S3-compatible disk).', SocialAccountStatus::Active],
    'a video' => [fn () => claimedGooglePost([tap(Asset::factory()->withVersion()->create(['workspace_id' => test()->workspace->id]), fn (Asset $asset) => $asset->currentVersion->forceFill(['mime_type' => 'video/mp4'])->save())->id]), 'Google Business Profile posts made automatically take one photo, not a video.', SocialAccountStatus::Active],
]);

it('posts nothing for an account that is not a Business Profile location', function (array $account) {
    Http::fake();
    $publication = claimedGooglePost();
    $publication->socialAccount->forceFill($account)->save();

    expect(app(GoogleBusinessPublisher::class)->publish($publication, $publication->socialAccount->fresh(), []))
        ->outcome->toBe(PublishResult::Failed)
        ->error->toBe('This account is not a Google Business Profile location.');
    Http::assertNothingSent();
})->with([
    'an account on another platform' => [['platform' => SocialPlatform::Facebook]],
    'a location without its account' => [['external_id' => 'locations/2222222222222222222']],
]);

it('reads no post figures or followers from Google', function () {
    Http::fake();
    $account = SocialAccount::factory()->googleBusiness($this->connection)->create(['workspace_id' => $this->workspace->id]);

    expect(app(GoogleBusinessPublisher::class)->insights($account, 'accounts/1/locations/2/localPosts/3'))->toBeNull()
        ->and($this->engine->refreshFollowers())->toBe(0);
    Http::assertNothingSent();
});
