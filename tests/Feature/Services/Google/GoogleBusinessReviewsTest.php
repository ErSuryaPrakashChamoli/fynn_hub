<?php

use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Enums\Plan;
use App\Enums\ReputationPlatform;
use App\Enums\ReputationStatus;
use App\Enums\Sentiment;
use App\Jobs\ImportGoogleReviews;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\GoogleConnection;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Models\ReputationItem;
use App\Models\ReputationSource;
use App\Models\User;
use App\Services\Google\GoogleBusinessProfile;
use App\Services\Google\GoogleBusinessReviews;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.google.client_id' => '1234567890-fli.apps.googleusercontent.com',
        'fynnhub.google.client_secret' => 'GOCSPX-test-client-secret',
    ]);
    $this->connection = GoogleConnection::factory()->create(['google_email' => 'reviews@agency.example', 'access_token' => 'ya29.current', 'access_token_expires_at' => now()->addDays(3)]);
    $this->source = ReputationSource::factory()->googleBusiness($this->connection)->create(['name' => 'Pune branch']);
});

/**
 * A review as Google's reviews list gives it.
 *
 * @return array<string, mixed>
 */
function gbpReview(string $id, string $stars, string $comment, string $updated, ?string $reply = null): array
{
    return array_filter([
        'name' => 'accounts/111111111111111111111/locations/2222222222222222222/reviews/'.$id,
        'reviewId' => $id,
        'reviewer' => ['displayName' => 'Reviewer '.$id, 'isAnonymous' => false],
        'starRating' => $stars,
        'comment' => $comment,
        'createTime' => $updated,
        'updateTime' => $updated,
        'reviewReply' => $reply === null ? null : ['comment' => $reply, 'updateTime' => $updated, 'reviewReplyState' => 'APPROVED'],
    ], fn (mixed $value): bool => $value !== null);
}

function importGbpReviews(ReputationSource $source): ?int
{
    return app(GoogleBusinessReviews::class)->import($source->fresh());
}

it('reads the location\'s reviews as the connected account and records each new one', function () {
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(jsonFixture('google/gbp_reviews'))]);

    expect(importGbpReviews($this->source))->toBe(3);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://mybusiness.googleapis.com/v4/accounts/111111111111111111111/locations/2222222222222222222/reviews?')
        && $request['pageSize'] === 50
        && $request['orderBy'] === 'updateTime desc'
        && $request->hasHeader('Authorization', 'Bearer ya29.current'));
    expect(ReputationItem::query()->orderBy('published_at')->get()->map(fn (ReputationItem $item): array => [
        $item->external_id, $item->author_name, $item->rating, $item->body, $item->published_at->toIso8601String(), $item->sentiment, $item->status, $item->reply,
    ])->all())->toBe([
        ['AbFvOqm3', 'Rahul Verma', 4, '', '2026-12-10T08:00:00+00:00', Sentiment::Positive, ReputationStatus::Responded, 'Thank you, Rahul!'],
        ['AbFvOqm2', null, 1, 'Nobody called me back after I applied.', '2026-12-14T12:00:00+00:00', Sentiment::Negative, ReputationStatus::New, null],
        ['AbFvOqm1', 'Priya Sharma', 5, 'Quick loan approval and helpful staff.', '2026-12-15T09:30:00+00:00', Sentiment::Positive, ReputationStatus::New, null],
    ])
        ->and(ReputationItem::query()->where('external_id', 'AbFvOqm3')->sole())
        ->responded_at->toEqual(CarbonImmutable::parse('2026-12-11 10:00:00', 'UTC'))
        ->responded_by_user_id->toBeNull()
        ->and($this->source->fresh())->gbp_imported_at->toEqual(now())->gbp_last_error->toBeNull()
        ->and(AuditLog::query()->where('action', 'reputation.responded')->sole())->description->toBe('Reply found on the platform')->subject_id->toBe(ReputationItem::query()->where('external_id', 'AbFvOqm3')->value('id'))
        ->and(HttpCallLog::query()->sole())->integration->toBe(Integration::Google)->operation->toBe('gbp_reviews')->status_code->toBe(200);
});

it('takes each review\'s ID, author, dates and reply the way Google gives them', function () {
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['reviews' => [
        ['name' => 'accounts/111111111111111111111/locations/2222222222222222222/reviews/FromName', 'starRating' => 'FIVE', 'createTime' => '2026-12-16T08:00:00Z', 'updateTime' => '2026-12-16T08:00:00Z', 'reviewReply' => ['comment' => '  ', 'updateTime' => '2026-12-16T09:00:00Z']],
        ['name' => 'accounts/111111111111111111111/locations/2222222222222222222', 'starRating' => 'ONE', 'createTime' => '2026-12-16T08:00:00Z', 'updateTime' => '2026-12-16T08:00:00Z'],
        ['reviewId' => 'Anonymous', 'reviewer' => ['displayName' => 'A Google user', 'isAnonymous' => true], 'starRating' => 'TWO', 'createTime' => '2026-12-17T06:00:00Z', 'updateTime' => '2026-12-17T06:00:00Z'],
        ['reviewId' => 'Answered', 'starRating' => 'FIVE', 'createTime' => '2026-12-16T08:00:00Z', 'updateTime' => '2026-12-16T08:00:00Z', 'reviewReply' => ['comment' => 'Thanks!', 'updateTime' => '2026-12-17T06:00:00Z']],
        ['reviewId' => 'Edited', 'reviewer' => ['displayName' => 'Meera Joshi', 'isAnonymous' => false], 'starRating' => 'FOUR', 'createTime' => '2026-12-01T08:00:00Z', 'updateTime' => '2026-12-16T08:00:00Z', 'reviewReply' => ['comment' => 'Thank you, Meera!', 'updateTime' => '2026-12-16T15:30:00+05:30']],
    ]])]);

    expect(importGbpReviews($this->source))->toBe(4)
        ->and(ReputationItem::query()->orderBy('external_id')->get()->map(fn (ReputationItem $item): array => [
            $item->external_id, $item->author_name, $item->published_at->toIso8601String(), $item->status, $item->reply, $item->responded_at?->toIso8601String(),
        ])->all())->toBe([
            ['Anonymous', null, '2026-12-17T05:30:00+00:00', ReputationStatus::New, null, null],
            ['Answered', null, '2026-12-16T08:00:00+00:00', ReputationStatus::Responded, 'Thanks!', '2026-12-17T05:30:00+00:00'],
            ['Edited', 'Meera Joshi', '2026-12-01T08:00:00+00:00', ReputationStatus::Responded, 'Thank you, Meera!', '2026-12-16T10:00:00+00:00'],
            ['FromName', null, '2026-12-16T08:00:00+00:00', ReputationStatus::New, null, null],
        ]);
});

it('records each review once and takes in what changed on Google', function () {
    Http::fake(['mybusiness.googleapis.com/*' => Http::sequence()
        ->push(['reviews' => [gbpReview('R1', 'FIVE', 'Great service', '2026-12-15T09:30:00Z'), gbpReview('R2', 'ONE', 'Nobody called back', '2026-12-14T12:00:00Z')]])
        ->push(['reviews' => [
            gbpReview('R2', 'THREE', 'They called back the next day', '2026-12-16T12:00:00Z'),
            gbpReview('R1', 'FIVE', "Great service \n", '2026-12-15T09:30:00Z', reply: 'Thank you!'),
        ]])]);

    importGbpReviews($this->source);
    $this->travel(1)->hour();

    expect(importGbpReviews($this->source))->toBe(0)
        ->and(ReputationItem::query()->count())->toBe(2)
        ->and(ReputationItem::query()->where('external_id', 'R2')->sole())
        ->rating->toBe(3)
        ->body->toBe('They called back the next day')
        ->sentiment->toBe(Sentiment::Neutral)
        ->status->toBe(ReputationStatus::New)
        ->response_due_at->toEqual(CarbonImmutable::parse('2026-12-20 11:00', 'Asia/Kolkata'))
        ->and(ReputationItem::query()->where('external_id', 'R1')->sole())
        ->status->toBe(ReputationStatus::Responded)
        ->reply->toBe('Thank you!')
        ->and(AuditLog::query()->where('action', 'reputation.revised')->sole())
        ->subject_id->toBe(ReputationItem::query()->where('external_id', 'R2')->value('id'))
        ->properties->toBe(['rating_from' => 1, 'rating_to' => 3]);
});

it('judges a review that loses its stars on Google by its words', function () {
    Http::fake(['mybusiness.googleapis.com/*' => Http::sequence()
        ->push(['reviews' => [gbpReview('R1', 'FIVE', 'Great service', '2026-12-15T09:30:00Z')]])
        ->push(['reviews' => [gbpReview('R1', 'STAR_RATING_UNSPECIFIED', 'Terrible and rude staff', '2026-12-16T09:30:00Z')]])]);

    importGbpReviews($this->source);
    importGbpReviews($this->source);

    expect(ReputationItem::query()->sole())
        ->rating->toBeNull()
        ->sentiment->toBe(Sentiment::Negative)
        ->sentiment_source->toBe(ReputationItem::SentimentFromWords);
});

it('keeps a member\'s sentiment and a response given in FLI when the review changes on Google', function () {
    $judged = ReputationItem::factory()->for($this->source, 'source')->create(['external_id' => 'R1', 'fingerprint' => hash('sha256', 'id|R1'), 'rating' => 2, 'sentiment' => Sentiment::Neutral, 'sentiment_source' => ReputationItem::SentimentFromMember]);
    $answered = ReputationItem::factory()->for($this->source, 'source')->create(['external_id' => 'R2', 'fingerprint' => hash('sha256', 'id|R2'), 'status' => ReputationStatus::Responded, 'reply' => 'Sorry, we have called you.', 'responded_at' => now()->subDay()]);
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['reviews' => [
        gbpReview('R1', 'ONE', 'Worse than I said', '2026-12-16T12:00:00Z'),
        gbpReview('R2', 'TWO', 'Still waiting', '2026-12-16T12:00:00Z', reply: 'A reply posted on Google'),
    ]])]);

    importGbpReviews($this->source);

    expect($judged->fresh())->rating->toBe(1)->sentiment->toBe(Sentiment::Neutral)->sentiment_source->toBe(ReputationItem::SentimentFromMember)
        ->and($answered->fresh())->reply->toBe('Sorry, we have called you.')->status->toBe(ReputationStatus::Responded);
});

it('reads the reviews of the last 90 days the first time, then back to a day before the last import', function () {
    Http::fake(['mybusiness.googleapis.com/*' => Http::sequence()
        ->push(['reviews' => [gbpReview('R1', 'FIVE', 'New', '2026-12-16T09:00:00Z')], 'nextPageToken' => 'page-2'])
        ->push(['reviews' => [gbpReview('R2', 'FOUR', 'Recent enough', '2026-09-20T00:00:00Z'), gbpReview('R3', 'FOUR', 'Too old', '2026-09-17T00:00:00Z')], 'nextPageToken' => 'page-3'])
        ->push(['reviews' => [gbpReview('R4', 'FIVE', 'Since the last import', '2026-12-17T03:00:00Z'), gbpReview('R5', 'ONE', 'Before it', '2026-12-16T04:00:00Z')], 'nextPageToken' => 'page-2'])]);

    importGbpReviews($this->source);
    ReputationItem::query()->update(['status' => ReputationStatus::Responded]);
    $this->travelTo(CarbonImmutable::parse('2026-12-18 11:00', 'Asia/Kolkata'));
    importGbpReviews($this->source);

    expect(ReputationItem::query()->orderBy('external_id')->pluck('external_id')->all())->toBe(['R1', 'R2', 'R4'])
        ->and(collect(Http::recorded())->map(fn (array $pair): ?string => $pair[0]['pageToken'] ?? null)->all())->toBe([null, 'page-2', null]);
});

it('reads back to the oldest review still waiting for a response, to find a reply posted to it on Google', function () {
    $this->source->forceFill(['gbp_imported_at' => now()->subHour()])->save();
    $waiting = ReputationItem::factory()->for($this->source, 'source')->create(['external_id' => 'OLD', 'fingerprint' => hash('sha256', 'id|OLD'), 'published_at' => '2026-11-01 10:00:00']);
    ReputationItem::factory()->for($this->source, 'source')->create(['external_id' => 'ANSWERED', 'fingerprint' => hash('sha256', 'id|ANSWERED'), 'published_at' => '2026-06-01 10:00:00', 'status' => ReputationStatus::Responded]);
    Http::fake(['mybusiness.googleapis.com/*' => Http::sequence()
        ->push(['reviews' => [gbpReview('NEW', 'FIVE', 'New', '2026-12-17T03:00:00Z')], 'nextPageToken' => 'page-2'])
        ->push(['reviews' => [gbpReview('OLD', 'TWO', 'Slow', '2026-11-01T10:00:00Z', reply: 'Sorry, we have called you.')], 'nextPageToken' => 'page-3'])
        ->push(['reviews' => [gbpReview('OLDER', 'FIVE', 'Fine', '2026-10-01T10:00:00Z')], 'nextPageToken' => 'page-4'])]);

    expect(importGbpReviews($this->source))->toBe(1);

    Http::assertSentCount(3);
    expect($waiting->fresh())->status->toBe(ReputationStatus::Responded)->reply->toBe('Sorry, we have called you.')
        ->and(ReputationItem::query()->where('external_id', 'OLDER')->exists())->toBeFalse();
});

it('does not read further back for a review entered by hand', function () {
    $this->source->forceFill(['gbp_imported_at' => now()->subHour()])->save();
    ReputationItem::factory()->for($this->source, 'source')->create(['external_id' => null, 'status' => ReputationStatus::New, 'published_at' => '2026-06-01 10:00:00']);
    Http::fake(['mybusiness.googleapis.com/*' => Http::sequence()
        ->push(['reviews' => [gbpReview('NEW', 'FIVE', 'New', '2026-12-17T03:00:00Z'), gbpReview('OLDER', 'FIVE', 'Fine', '2026-10-01T10:00:00Z')], 'nextPageToken' => 'page-2'])
        ->push(['reviews' => [gbpReview('OLDEST', 'FIVE', 'Fine', '2026-09-01T10:00:00Z')]])]);

    expect(importGbpReviews($this->source))->toBe(1);

    Http::assertSentCount(1);
});

it('stops after 20 pages, however many Google has', function () {
    $page = 0;
    Http::fake(['mybusiness.googleapis.com/*' => function () use (&$page) {
        $page++;

        return Http::response(['reviews' => [gbpReview('R'.$page, 'FIVE', 'Good', '2026-12-16T09:00:00Z')], 'nextPageToken' => 'more']);
    }]);

    expect(importGbpReviews($this->source))->toBe(20);

    Http::assertSentCount(20);
});

it('keeps why Google refused, raises an alert, and keeps the reviews it had', function (Closure $answer, string $reason) {
    $kept = ReputationItem::factory()->for($this->source, 'source')->create();
    Http::fake(['mybusiness.googleapis.com/*' => $answer]);

    expect(importGbpReviews($this->source))->toBeNull()
        ->and($this->source->fresh())->gbp_last_error->toBe($reason)->gbp_imported_at->toBeNull()
        ->and(Alert::query()->where('key', 'google.business_reviews.'.$this->source->id)->sole())
        ->status->toBe(AlertStatus::Open)
        ->message->toBe('Pune branch: '.$reason)
        ->and($kept->fresh())->not->toBeNull();
})->with([
    'no access to the location' => [fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403), 'The Google account reviews@agency.example cannot manage the Business Profile location accounts/111111111111111111111/locations/2222222222222222222 (The caller does not have permission). Make it a manager of the profile in Google Business Profile; Google must also have approved FLI\'s access to the Business Profile APIs.'],
    'no such location' => [fn () => Http::response(googleApiError(404, 'NOT_FOUND', 'Requested entity was not found.'), 404), 'Google Business Profile has no location accounts/111111111111111111111/locations/2222222222222222222 that this account can see (Requested entity was not found.).'],
    'a refused access token' => [fn () => Http::response(googleApiError(401, 'UNAUTHENTICATED', 'Request had invalid authentication credentials.'), 401), 'Google did not accept FLI\'s access for reviews@agency.example (Request had invalid authentication credentials.). It is renewed on the next try.'],
    'no quota' => [fn () => Http::response(googleApiError(429, 'RESOURCE_EXHAUSTED', 'Quota exceeded for quota metric \'Requests\' and limit \'Requests per minute\' of service \'mybusiness.googleapis.com\'.'), 429), 'Google Business Profile could not answer now (429: Quota exceeded for quota metric \'Requests\' and limit \'Requests per minute\' of service \'mybusiness.googleapis.com\'.). It is tried again on the next import.'],
    'a server error' => [fn () => Http::response(googleApiError(503, 'UNAVAILABLE', 'The service is currently unavailable.'), 503), 'Google Business Profile could not answer now (503: The service is currently unavailable.). It is tried again on the next import.'],
    'no answer' => [fn () => throw new ConnectionException('cURL error 28: timed out'), 'Google Business Profile could not answer now (no answer: Could not reach Google: cURL error 28: timed out). It is tried again on the next import.'],
    'an unverified location' => [fn () => Http::response(googleApiError(400, 'FAILED_PRECONDITION', 'Precondition check failed.'), 400), 'Google Business Profile refused the request (400: Precondition check failed.). Only verified locations can be used.'],
]);

it('resolves the alert and clears the reason once an import works again', function () {
    $down = true;
    Http::fake(['mybusiness.googleapis.com/*' => function () use (&$down) {
        return $down ? Http::response(googleApiError(503, 'UNAVAILABLE', 'Down.'), 503) : Http::response(['reviews' => []]);
    }]);
    importGbpReviews($this->source);
    $down = false;

    expect(importGbpReviews($this->source))->toBe(0)
        ->and($this->source->fresh()->gbp_last_error)->toBeNull()
        ->and(Alert::query()->where('key', 'google.business_reviews.'.$this->source->id)->sole()->status)->toBe(AlertStatus::Resolved);
});

it('does nothing for a source whose reviews are not read from Google', function (Closure $source) {
    Http::fake();

    expect(importGbpReviews($source()))->toBeNull();

    Http::assertNothingSent();
    expect(ReputationItem::query()->count())->toBe(0);
})->with([
    'no Google account' => [fn () => ReputationSource::factory()->create()],
    'an account but no location' => [fn () => ReputationSource::factory()->create(['google_connection_id' => test()->connection->id])],
    'a switched-off source' => [fn () => ReputationSource::factory()->googleBusiness(test()->connection)->create(['is_active' => false])],
]);

it('does not ask Google through an account that has not given FLI Business Profile access', function () {
    Http::fake();
    $source = ReputationSource::factory()->googleBusiness(GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'ga@agency.example']))->create();

    importGbpReviews($source);

    Http::assertNothingSent();
    expect($source->fresh()->gbp_last_error)->toBe('The Google account ga@agency.example has not given FLI access to Google Business Profile. Connect it again under Integrations → Google accounts and leave that box ticked.');
});

it('connects a Google source to a location the account manages, and reads its reviews', function () {
    Bus::fake([ImportGoogleReviews::class]);
    $source = ReputationSource::factory()->create(['name' => 'Acme Pune', 'gbp_last_error' => 'Google Business Profile could not answer now (503: Down.).']);
    Http::fake([
        'mybusiness.googleapis.com/*' => Http::response(['reviews' => [], 'totalReviewCount' => 0]),
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response(['accounts' => [['name' => 'accounts/111111111111111111111', 'accountName' => 'Anil Kumar']]]),
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(jsonFixture('google/gbp_locations')),
    ]);

    app(GoogleBusinessReviews::class)->connect($source, $this->connection->id, ' accounts/111111111111111111111/locations/2222222222222222222 ');

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://mybusiness.googleapis.com/v4/accounts/111111111111111111111/locations/2222222222222222222/reviews?') && $request['pageSize'] === 1);
    expect($source->fresh())
        ->google_connection_id->toBe($this->connection->id)
        ->gbp_location->toBe('accounts/111111111111111111111/locations/2222222222222222222')
        ->gbp_location_title->toBe('Acme Lending, Pune')
        ->gbp_last_error->toBeNull()
        ->importsGoogleReviews()->toBeTrue();
    Bus::assertDispatched(ImportGoogleReviews::class, fn (ImportGoogleReviews $job): bool => $job->sourceId === $source->id && $job->queue === 'sync');
});

it('reads the last 90 days again after moving to another location, but not after connecting the same one again', function () {
    Bus::fake([ImportGoogleReviews::class]);
    Http::fake([
        'mybusiness.googleapis.com/*' => Http::response(['reviews' => []]),
        'mybusinessaccountmanagement.googleapis.com/*' => Http::response(['accounts' => []]),
    ]);
    $this->source->forceFill(['gbp_imported_at' => now()->subHour()])->save();

    app(GoogleBusinessReviews::class)->connect($this->source, $this->connection->id, 'accounts/111111111111111111111/locations/2222222222222222222');
    expect($this->source->fresh()->gbp_imported_at)->toEqual(now()->subHour());

    app(GoogleBusinessReviews::class)->connect($this->source, $this->connection->id, 'accounts/111111111111111111111/locations/4444444444444444444');
    expect($this->source->fresh())->gbp_imported_at->toBeNull()->gbp_location_title->toBeNull();
});

it('refuses a Google account or location FLI cannot read reviews from, and saves nothing', function (Closure $source, Closure $connection, string $location, Closure $answer, string $field, string $message) {
    Bus::fake([ImportGoogleReviews::class]);
    $source = $source();
    Http::fake(['mybusiness.googleapis.com/*' => $answer]);

    expect(fn () => app(GoogleBusinessReviews::class)->connect($source, $connection(), $location))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()[$field] ?? null)->toBe([$message]));
    expect($source->fresh())->google_connection_id->toBeNull()->gbp_location->toBeNull();
    Bus::assertNothingDispatched();
})->with([
    'no Google account' => [fn () => ReputationSource::factory()->create(), fn () => null, 'accounts/1/locations/2', fn () => Http::response([]), 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
    'another organization\'s account' => [fn () => ReputationSource::factory()->create(), fn () => TenantContext::run(Organization::factory()->create(), fn (): int => GoogleConnection::factory()->create()->id), 'accounts/1/locations/2', fn () => Http::response([]), 'google_connection_id', 'Choose a Google account connected under Integrations → Google accounts.'],
    'an account without Business Profile access' => [fn () => ReputationSource::factory()->create(), fn () => GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'ga@agency.example'])->id, 'accounts/1/locations/2', fn () => Http::response([]), 'google_connection_id', 'ga@agency.example cannot be used for Google Business Profile: connect it again under Integrations → Google accounts with that box ticked, or choose another.'],
    'a disconnected account' => [fn () => ReputationSource::factory()->create(), fn () => GoogleConnection::factory()->inactive()->create(['google_email' => 'old@agency.example'])->id, 'accounts/1/locations/2', fn () => Http::response([]), 'google_connection_id', 'old@agency.example cannot be used for Google Business Profile: connect it again under Integrations → Google accounts with that box ticked, or choose another.'],
    'a location without its account' => [fn () => ReputationSource::factory()->create(), fn () => test()->connection->id, 'locations/2222222222222222222', fn () => Http::response([]), 'gbp_location', 'Choose the location from the list, or enter it as accounts/…/locations/… .'],
    'a location with more around it' => [fn () => ReputationSource::factory()->create(), fn () => test()->connection->id, 'accounts/1/locations/2/reviews', fn () => Http::response([]), 'gbp_location', 'Choose the location from the list, or enter it as accounts/…/locations/… .'],
    'a Maps link' => [fn () => ReputationSource::factory()->create(), fn () => test()->connection->id, 'https://maps.app.goo.gl/abc', fn () => Http::response([]), 'gbp_location', 'Choose the location from the list, or enter it as accounts/…/locations/… .'],
    'a location the account cannot manage' => [fn () => ReputationSource::factory()->create(), fn () => test()->connection->id, 'accounts/1/locations/2', fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403), 'gbp_location', 'The Google account reviews@agency.example cannot manage the Business Profile location accounts/1/locations/2 (The caller does not have permission). Make it a manager of the profile in Google Business Profile; Google must also have approved FLI\'s access to the Business Profile APIs.'],
    'Google not answering' => [fn () => ReputationSource::factory()->create(), fn () => test()->connection->id, 'accounts/1/locations/2', fn () => Http::response(googleApiError(503, 'UNAVAILABLE', 'The service is currently unavailable.'), 503), 'gbp_location', 'Google Business Profile could not answer now (503: The service is currently unavailable.). Try again in a few minutes.'],
    'a source on another platform' => [fn () => ReputationSource::factory()->create(['platform' => ReputationPlatform::Facebook]), fn () => test()->connection->id, 'accounts/1/locations/2', fn () => Http::response([]), 'gbp_location', 'Only a Google Business Profile source can read its reviews from Google.'],
    'a switched-off source' => [fn () => ReputationSource::factory()->create(['is_active' => false]), fn () => test()->connection->id, 'accounts/1/locations/2', fn () => Http::response([]), 'gbp_location', 'This source is switched off.'],
]);

it('refuses to connect through a Google sign-in that Google no longer accepts', function () {
    Bus::fake([ImportGoogleReviews::class]);
    $this->connection->forceFill(['access_token_expires_at' => now()->subMinute()])->save();
    $source = ReputationSource::factory()->create();
    Http::fake(['oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.'], 400)]);

    expect(fn () => app(GoogleBusinessReviews::class)->connect($source, $this->connection->id, 'accounts/1/locations/2'))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()['gbp_location'] ?? null)->toBe(['Google no longer accepts the sign-in of reviews@agency.example. Connect it again under Integrations → Google accounts.']));
    expect($source->fresh()->gbp_location)->toBeNull();
    Bus::assertNothingDispatched();
});

it('stops reading a source\'s reviews from Google but keeps them, and resolves its alert', function () {
    $kept = ReputationItem::factory()->for($this->source, 'source')->create();
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(googleApiError(503, 'UNAVAILABLE', 'Down.'), 503)]);
    importGbpReviews($this->source);

    app(GoogleBusinessReviews::class)->disconnect($this->source->fresh());

    expect($this->source->fresh())
        ->google_connection_id->toBeNull()
        ->gbp_location->toBeNull()
        ->gbp_last_error->toBeNull()
        ->importsGoogleReviews()->toBeFalse()
        ->and($kept->fresh())->not->toBeNull()
        ->and(Alert::query()->where('key', 'google.business_reviews.'.$this->source->id)->sole()->status)->toBe(AlertStatus::Resolved);
});

it('lists the locations of every Business Profile account the Google account manages, once each', function () {
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => Http::sequence()
            ->push(['accounts' => [jsonFixture('google/gbp_accounts')['accounts'][0]], 'nextPageToken' => 'accounts-2'])
            ->push(['accounts' => [jsonFixture('google/gbp_accounts')['accounts'][1], ['name' => 'not-an-account']]]),
        'mybusinessbusinessinformation.googleapis.com/v1/accounts/111111111111111111111/locations*' => Http::response(['locations' => [jsonFixture('google/gbp_locations')['locations'][0]]]),
        'mybusinessbusinessinformation.googleapis.com/v1/accounts/333333333333333333333/locations*' => Http::response(['locations' => [...jsonFixture('google/gbp_locations')['locations'], ['name' => 'locations/5555555555555555555'], ['name' => 'locations/branch-6', 'title' => 'Not a location']]]),
    ]);

    expect(app(GoogleBusinessProfile::class)->locations($this->connection))->toBe([
        'locations' => [
            'accounts/333333333333333333333/locations/5555555555555555555' => 'accounts/333333333333333333333/locations/5555555555555555555',
            'accounts/333333333333333333333/locations/4444444444444444444' => 'Acme Lending, Nashik',
            'accounts/111111111111111111111/locations/2222222222222222222' => 'Acme Lending, Pune',
        ],
        'error' => null,
    ]);
    $requests = collect(Http::recorded())->map(fn (array $pair): Request => $pair[0]);
    expect($requests->map(fn (Request $request): string => $request->method().' '.$request->url())->all())->toBe([
        'GET https://mybusinessaccountmanagement.googleapis.com/v1/accounts?pageSize=20',
        'GET https://mybusinessaccountmanagement.googleapis.com/v1/accounts?pageSize=20&pageToken=accounts-2',
        'GET https://mybusinessbusinessinformation.googleapis.com/v1/accounts/111111111111111111111/locations?pageSize=100&readMask=name%2Ctitle%2CstorefrontAddress',
        'GET https://mybusinessbusinessinformation.googleapis.com/v1/accounts/333333333333333333333/locations?pageSize=100&readMask=name%2Ctitle%2CstorefrontAddress',
    ]);
});

it('says why the locations could not be listed', function (Closure $connection, Closure $accounts, Closure $locations, string $error) {
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => $accounts,
        'mybusinessbusinessinformation.googleapis.com/*' => $locations,
    ]);

    expect(app(GoogleBusinessProfile::class)->locations($connection()))->toBe(['locations' => [], 'error' => $error]);
})->with([
    'accounts refused' => [fn () => test()->connection, fn () => Http::response(googleApiError(429, 'RESOURCE_EXHAUSTED', 'Quota exceeded for quota metric \'Requests\' with limit 0.'), 429), fn () => Http::response([]), 'Google Business Profile did not list the accounts: Quota exceeded for quota metric \'Requests\' with limit 0.'],
    'locations refused' => [fn () => test()->connection, fn () => Http::response(jsonFixture('google/gbp_accounts')), fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'My Business Business Information API has not been used in project 1234567890 before or it is disabled.'), 403), 'Google Business Profile did not list the locations of Anil Kumar: My Business Business Information API has not been used in project 1234567890 before or it is disabled.'],
    'no Business Profile access' => [fn () => GoogleConnection::factory()->onlyFor()->create(['google_email' => 'none@agency.example']), fn () => Http::response([]), fn () => Http::response([]), 'The Google account none@agency.example has not given FLI access to Google Business Profile. Connect it again under Integrations → Google accounts and leave that box ticked.'],
]);

it('remembers each Google account\'s locations for five minutes, but not a failure to list them', function () {
    $down = true;
    Http::fake([
        'mybusinessaccountmanagement.googleapis.com/*' => function () use (&$down) {
            return $down ? Http::response(googleApiError(503, 'UNAVAILABLE', 'Down.'), 503) : Http::response(['accounts' => [['name' => 'accounts/111111111111111111111']]]);
        },
        'mybusinessbusinessinformation.googleapis.com/*' => Http::response(jsonFixture('google/gbp_locations')),
    ]);
    $profile = app(GoogleBusinessProfile::class);

    expect($profile->cachedLocations($this->connection)['error'])->toBe('Google Business Profile did not list the accounts: Down.');
    $down = false;
    expect($profile->cachedLocations($this->connection)['locations'])->toHaveCount(2);
    $down = true;
    $this->travel(4)->minutes();
    expect($profile->cachedLocations($this->connection)['locations'])->toHaveCount(2);
    Http::assertSentCount(3);
    expect($profile->cachedLocations(GoogleConnection::factory()->create(['access_token' => 'ya29.other', 'access_token_expires_at' => now()->addDay()]))['error'])->toBe('Google Business Profile did not list the accounts: Down.');

    $this->travel(2)->minutes();
    expect($profile->cachedLocations($this->connection)['error'])->not->toBeNull();
});

it('posts the approved reply to the review on Google and records it as the response', function () {
    $user = User::factory()->admin()->create();
    $item = ReputationItem::factory()->for($this->source, 'source')->create(['external_id' => 'AbFvOqm2', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Sorry about the wait: our team will call you today.']);
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['comment' => 'Sorry about the wait: our team will call you today.', 'updateTime' => '2026-12-17T05:30:00Z', 'reviewReplyState' => 'PENDING'])]);

    app(GoogleBusinessReviews::class)->reply($item, $user);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/111111111111111111111/locations/2222222222222222222/reviews/AbFvOqm2/reply'
        && $request->data() === ['comment' => 'Sorry about the wait: our team will call you today.']);
    expect($item->fresh())
        ->status->toBe(ReputationStatus::Responded)
        ->reply->toBe('Sorry about the wait: our team will call you today.')
        ->responded_by_user_id->toBe($user->id)
        ->responded_at->toEqual(now())
        ->and(HttpCallLog::query()->sole()->operation)->toBe('gbp_reply');
});

it('posts a reply of up to 4096 bytes without the spaces around it, to a review whose ID needs escaping', function () {
    $reply = str_repeat('é', 2048);
    $item = ReputationItem::factory()->for($this->source, 'source')->create(['external_id' => 'AbFv+Oqm=2', 'status' => ReputationStatus::Approved, 'reply_draft' => "  {$reply}\n"]);
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(['comment' => $reply, 'updateTime' => '2026-12-17T05:30:00Z', 'reviewReplyState' => 'PENDING'])]);

    app(GoogleBusinessReviews::class)->reply($item, User::factory()->admin()->create());

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://mybusiness.googleapis.com/v4/accounts/111111111111111111111/locations/2222222222222222222/reviews/AbFv%2BOqm%3D2/reply'
        && $request->data() === ['comment' => $reply]);
    expect($item->fresh())->status->toBe(ReputationStatus::Responded)->reply->toBe($reply);
});

it('refuses to post a reply Google cannot take, and records nothing', function (Closure $item, Closure $answer, string $message) {
    $item = $item();
    $status = $item->status;
    Http::fake(['mybusiness.googleapis.com/*' => $answer]);

    expect(fn () => app(GoogleBusinessReviews::class)->reply($item, User::factory()->admin()->create()))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()['reply'] ?? null)->toBe([$message]));
    expect($item->fresh())->status->toBe($status)->responded_at->toBeNull();
})->with([
    'a reply not approved' => [fn () => ReputationItem::factory()->for(test()->source, 'source')->create(['external_id' => 'R1', 'status' => ReputationStatus::Drafted, 'reply_draft' => 'Thanks']), fn () => Http::response([]), 'Approve the reply before posting it.'],
    'a review not read from Google' => [fn () => ReputationItem::factory()->create(['external_id' => 'R1', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']), fn () => Http::response([]), 'This review was not read from Google: post the reply on the platform and record it.'],
    'a review added by hand' => [fn () => ReputationItem::factory()->for(test()->source, 'source')->create(['external_id' => null, 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']), fn () => Http::response([]), 'This review was not read from Google: post the reply on the platform and record it.'],
    'a reply longer than Google takes' => [fn () => ReputationItem::factory()->for(test()->source, 'source')->create(['external_id' => 'R1', 'status' => ReputationStatus::Approved, 'reply_draft' => str_repeat('é', 2049)]), fn () => Http::response([]), 'Google takes replies of up to 4096 bytes; this one has 4098. Shorten it and approve it again.'],
    'a review removed on Google' => [fn () => ReputationItem::factory()->for(test()->source, 'source')->create(['external_id' => 'R1', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']), fn () => Http::response(googleApiError(404, 'NOT_FOUND', 'Requested entity was not found.'), 404), 'Google has no such review any more: it may have been removed (Requested entity was not found.).'],
    'Google down' => [fn () => ReputationItem::factory()->for(test()->source, 'source')->create(['external_id' => 'R1', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']), fn () => Http::response(googleApiError(503, 'UNAVAILABLE', 'Down.'), 503), 'Google could not take the reply now (503: Down.). Try again: posting again replaces the reply rather than adding one.'],
    'an account without Business Profile access' => [fn () => ReputationItem::factory()->for(ReputationSource::factory()->googleBusiness(GoogleConnection::factory()->onlyFor(GoogleConnection::AnalyticsScope)->create(['google_email' => 'ga@agency.example'])), 'source')->create(['external_id' => 'R1', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']), fn () => Http::response([]), 'The Google account ga@agency.example has not given FLI access to Google Business Profile. Connect it again under Integrations → Google accounts and leave that box ticked.'],
    'no access' => [fn () => ReputationItem::factory()->for(test()->source, 'source')->create(['external_id' => 'R1', 'status' => ReputationStatus::Approved, 'reply_draft' => 'Thanks']), fn () => Http::response(googleApiError(403, 'PERMISSION_DENIED', 'The caller does not have permission'), 403), 'The Google account reviews@agency.example cannot manage the Business Profile location accounts/111111111111111111111/locations/2222222222222222222 (The caller does not have permission). Make it a manager of the profile in Google Business Profile; Google must also have approved FLI\'s access to the Business Profile APIs.'],
]);

it('reads the reviews of every connected Google source whose plan includes reviews', function () {
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn (): ReputationSource => ReputationSource::factory()->googleBusiness(location: 'accounts/9/locations/9')->create());
    ReputationSource::factory()->googleBusiness($this->connection, 'accounts/7/locations/7')->create(['name' => 'Switched off', 'is_active' => false]);
    ReputationSource::factory()->create(['name' => 'Not connected', 'platform' => ReputationPlatform::Google, 'gbp_location' => 'accounts/6/locations/6']);
    ReputationSource::factory()->create(['name' => 'No location', 'platform' => ReputationPlatform::Google, 'google_connection_id' => $this->connection->id]);
    ReputationSource::factory()->googleBusiness($this->connection, 'accounts/8/locations/8')->create(['name' => 'Moved to Facebook', 'platform' => ReputationPlatform::Facebook]);
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(jsonFixture('google/gbp_reviews'))]);

    $this->artisan('fynnhub:google-reviews')
        ->expectsOutputToContain('Pune branch: 3 new reviews.')
        ->doesntExpectOutputToContain('Not connected')
        ->doesntExpectOutputToContain('Moved to Facebook')
        ->doesntExpectOutputToContain('Switched off')
        ->doesntExpectOutputToContain('No location')
        ->assertSuccessful();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/accounts/111111111111111111111/locations/2222222222222222222/reviews'));
    expect(ReputationItem::query()->pluck('organization_id')->unique()->all())->toBe([$this->organization->id]);
});

it('says which sources could not be read, and goes on with the others', function () {
    $other = ReputationSource::factory()->googleBusiness($this->connection, 'accounts/7/locations/7')->create(['name' => 'Nashik branch']);
    Http::fake([
        'mybusiness.googleapis.com/v4/accounts/111111111111111111111/*' => Http::response(googleApiError(503, 'UNAVAILABLE', 'Down.'), 503),
        'mybusiness.googleapis.com/v4/accounts/7/*' => Http::response(['reviews' => []]),
    ]);

    $this->artisan('fynnhub:google-reviews')
        ->expectsOutputToContain('Pune branch: Google Business Profile could not answer now (503: Down.)')
        ->expectsOutputToContain('Nashik branch: 0 new reviews.')
        ->assertSuccessful();

    expect($other->fresh()->gbp_imported_at)->not->toBeNull();
});

it('reads nothing while Google sign-in is not configured', function () {
    config(['fynnhub.google.client_id' => null]);
    Http::fake();

    $this->artisan('fynnhub:google-reviews')->expectsOutputToContain('Google sign-in is not configured')->assertSuccessful();

    Http::assertNothingSent();
});

it('reads each source\'s reviews once at a time, while other sources\' go ahead', function () {
    Queue::fake();
    $other = ReputationSource::factory()->googleBusiness($this->connection, 'accounts/7/locations/7')->create();

    ImportGoogleReviews::dispatch($this->source->id);
    ImportGoogleReviews::dispatch($this->source->id);
    ImportGoogleReviews::dispatch($other->id);

    Queue::assertPushed(ImportGoogleReviews::class, 2);
});

it('reads a source\'s reviews in its own organization when queued', function () {
    $other = Organization::factory()->create();
    Http::fake(['mybusiness.googleapis.com/*' => Http::response(jsonFixture('google/gbp_reviews'))]);

    TenantContext::run($other, fn () => (new ImportGoogleReviews($this->source->id))->handle(app(GoogleBusinessReviews::class)));
    (new ImportGoogleReviews(999999))->handle(app(GoogleBusinessReviews::class));

    expect(ReputationItem::query()->withoutGlobalScopes()->pluck('organization_id')->unique()->all())->toBe([$this->organization->id]);
});
