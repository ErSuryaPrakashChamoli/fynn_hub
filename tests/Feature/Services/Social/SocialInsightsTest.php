<?php

use App\Enums\InsightSource;
use App\Enums\PublicationStatus;
use App\Enums\SocialPlatform;
use App\Models\AuditLog;
use App\Models\Publication;
use App\Models\PublicationInsight;
use App\Models\SocialAccount;
use App\Models\SocialAccountInsight;
use App\Models\User;
use App\Services\Social\SocialInsights;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 11:00', 'Asia/Kolkata'));
    $this->member = User::factory()->create();
    $this->account = SocialAccount::factory()->create(['platform' => SocialPlatform::LinkedIn, 'name' => 'Acme LinkedIn']);
    $this->insights = app(SocialInsights::class);
});

/**
 * A post on the test account published at the given time in India.
 */
function postOnAccount(string $publishedAt): Publication
{
    return Publication::factory()->published(CarbonImmutable::parse($publishedAt, 'Asia/Kolkata')->utc())->create([
        'workspace_id' => test()->account->workspace_id,
        'social_account_id' => test()->account->id,
    ]);
}

it('keeps figures a member read from the insights, correcting them when entered again for the same day', function () {
    $post = postOnAccount('2026-12-12 18:00');

    $first = $this->insights->recordPost($post, ['as_of' => '2026-12-14', 'reach' => '4000', 'likes' => '180', 'comments' => '12', 'shares' => '', 'saves' => '20', 'note' => ' From LinkedIn analytics '], $this->member);
    $this->insights->recordPost($post, ['as_of' => '2026-12-14', 'reach' => '4100', 'likes' => '185'], $this->member);
    $latest = $this->insights->recordPost($post, ['as_of' => '2026-12-15', 'reach' => '4600', 'likes' => '201', 'comments' => '15', 'clicks' => '33'], $this->member);

    expect($post->insights()->count())->toBe(2)
        ->and($first->fresh())->reach->toBe(4100)->likes->toBe(185)->comments->toBeNull()->note->toBeNull()->source->toBe(InsightSource::Entered)
        ->and($post->latestInsight->is($latest))->toBeTrue()
        ->and($latest)->recorded_by_user_id->toBe($this->member->id)->workspace_id->toBe($post->workspace_id)
        ->and($latest->engagements())->toBe(216)
        ->and(PublicationInsight::factory()->make(['likes' => null, 'comments' => null, 'shares' => null, 'saves' => null])->engagements())->toBeNull()
        ->and(AuditLog::query()->where('action', 'publication.insights_recorded')->latest('id')->first()->description)->toBe('Figures of a post on Acme LinkedIn entered as of 2026-12-15');
});

it('refuses figures that cannot be right', function (Closure $post, array $data, string $field) {
    try {
        $this->insights->recordPost($post(), $data, $this->member);
        $this->fail('The figures were accepted.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toHaveKey($field);
    }

    expect(PublicationInsight::query()->count())->toBe(0);
})->with([
    'a post not published' => [fn () => Publication::factory()->create(['status' => PublicationStatus::Scheduled]), ['as_of' => '2026-12-15', 'reach' => 10], 'as_of'],
    'no day' => [fn () => postOnAccount('2026-12-12 18:00'), ['reach' => 10], 'as_of'],
    'a day to come' => [fn () => postOnAccount('2026-12-12 18:00'), ['as_of' => '2026-12-16', 'reach' => 10], 'as_of'],
    'before the post went out' => [fn () => postOnAccount('2026-12-12 18:00'), ['as_of' => '2026-12-11', 'reach' => 10], 'as_of'],
    'a negative count' => [fn () => postOnAccount('2026-12-12 18:00'), ['as_of' => '2026-12-15', 'likes' => '-3'], 'likes'],
    'a count in fractions' => [fn () => postOnAccount('2026-12-12 18:00'), ['as_of' => '2026-12-15', 'views' => '10.5'], 'views'],
    'no figure' => [fn () => postOnAccount('2026-12-12 18:00'), ['as_of' => '2026-12-15', 'reach' => ''], 'reach'],
]);

it('takes the day of a post in the organisation\'s timezone', function () {
    $post = postOnAccount('2026-12-13 01:00');

    expect(fn () => $this->insights->recordPost($post, ['as_of' => '2026-12-12', 'reach' => 50], $this->member))->toThrow(ValidationException::class, 'The figures cannot be from before the post went out.')
        ->and($this->insights->recordPost($post, ['as_of' => '2026-12-13', 'reach' => 50], $this->member)->as_of->toDateString())->toBe('2026-12-13');
});

it('keeps follower counts per day and refuses one without a number', function () {
    $this->insights->recordAccount($this->account, ['as_of' => '2026-12-01', 'followers' => '5200'], $this->member);
    $this->insights->recordAccount($this->account, ['as_of' => '2026-12-15', 'followers' => '5450', 'note' => 'Page analytics'], $this->member);

    expect($this->account->latestInsight)->followers->toBe(5450)->note->toBe('Page analytics')->source->toBe(InsightSource::Entered)
        ->and(fn () => $this->insights->recordAccount($this->account, ['as_of' => '2026-12-15', 'followers' => ''], $this->member))->toThrow(ValidationException::class, 'Enter the number of followers.')
        ->and(fn () => $this->insights->recordAccount($this->account, ['as_of' => '2026-12-16', 'followers' => '10'], $this->member))->toThrow(ValidationException::class, 'The figures cannot be from the future.')
        ->and(AuditLog::query()->where('action', 'social_account.followers_recorded')->count())->toBe(2);
});

it('sums an account\'s posts of a period with the newest figures of each up to its end, and its followers', function () {
    $from = CarbonImmutable::parse('2026-11-16 00:00', 'Asia/Kolkata');
    $until = CarbonImmutable::parse('2026-12-15 23:59:59', 'Asia/Kolkata');
    $strong = postOnAccount('2026-12-01 10:00');
    $weak = postOnAccount('2026-12-05 10:00');
    postOnAccount('2026-12-10 10:00');
    $before = postOnAccount('2026-11-10 10:00');
    $none = ['reach' => null, 'views' => null, 'likes' => null, 'comments' => null, 'shares' => null, 'saves' => null];
    PublicationInsight::factory()->create(['publication_id' => $strong->id, 'as_of' => '2026-12-02', ...$none, 'reach' => 1000, 'likes' => 50]);
    PublicationInsight::factory()->create(['publication_id' => $strong->id, 'as_of' => '2026-12-09', 'source' => InsightSource::Synced, ...$none, 'reach' => 3000, 'views' => 3500, 'likes' => 150, 'comments' => 20, 'shares' => 10, 'saves' => 20]);
    PublicationInsight::factory()->create(['publication_id' => $strong->id, 'as_of' => '2026-12-16', ...$none, 'reach' => 9999, 'likes' => 999]);
    PublicationInsight::factory()->create(['publication_id' => $weak->id, 'as_of' => '2026-12-06', ...$none, 'reach' => 400, 'likes' => 30]);
    PublicationInsight::factory()->create(['publication_id' => $before->id, 'as_of' => '2026-11-20', ...$none, 'reach' => 7000, 'likes' => 700]);
    SocialAccountInsight::factory()->create(['social_account_id' => $this->account->id, 'as_of' => '2026-11-14', 'followers' => 5000]);
    SocialAccountInsight::factory()->create(['social_account_id' => $this->account->id, 'as_of' => '2026-11-15', 'followers' => 5100]);
    SocialAccountInsight::factory()->create(['social_account_id' => $this->account->id, 'as_of' => '2026-11-16', 'followers' => 5150]);
    SocialAccountInsight::factory()->create(['social_account_id' => $this->account->id, 'as_of' => '2026-12-14', 'source' => InsightSource::Synced, 'followers' => 5480]);

    $summary = $this->insights->accountSummary($this->account, $from, $until);

    expect($summary)->toMatchArray([
        'followers' => 5480, 'followers_change' => 380, 'followers_source' => InsightSource::Synced,
        'posts' => 3, 'measured' => 2, 'reach' => 3400, 'views' => 3500, 'engagements' => 230, 'average_engagement' => 115.0,
        'sources' => [InsightSource::Synced, InsightSource::Entered],
    ])
        ->and($summary['followers_as_of']->toDateString())->toBe('2026-12-14')
        ->and($summary['as_of']->toDateString())->toBe('2026-12-09')
        ->and(array_map(fn (array $post): array => [$post['publication']->id, $post['engagements'], $post['reach'], $post['source']], $summary['top']))
        ->toBe([[$strong->id, 200, 3000, InsightSource::Synced], [$weak->id, 30, 400, InsightSource::Entered]]);

    $empty = $this->insights->accountSummary(SocialAccount::factory()->create(), $from, $until);

    expect($empty)->toMatchArray(['followers' => null, 'followers_change' => null, 'posts' => 0, 'measured' => 0, 'reach' => null, 'engagements' => null, 'average_engagement' => null, 'as_of' => null, 'sources' => [], 'top' => []]);
});

it('counts a client\'s followers across its accounts as of the end of the period', function () {
    $other = SocialAccount::factory()->create(['workspace_id' => $this->account->workspace_id]);
    SocialAccountInsight::factory()->create(['social_account_id' => $this->account->id, 'as_of' => '2026-11-30', 'followers' => 5000]);
    SocialAccountInsight::factory()->create(['social_account_id' => $other->id, 'as_of' => '2026-11-20', 'source' => InsightSource::Synced, 'followers' => 1200]);
    SocialAccountInsight::factory()->create(['social_account_id' => $other->id, 'as_of' => '2026-12-02', 'followers' => 1300]);
    SocialAccountInsight::factory()->create(['followers' => 99999]);

    $summary = $this->insights->workspaceSummary($this->account->workspace_id, CarbonImmutable::parse('2026-11-01', 'Asia/Kolkata'), CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Kolkata'));

    expect($summary)->toMatchArray(['followers' => 6200, 'posts' => 0, 'engagements' => null, 'sources' => [InsightSource::Entered, InsightSource::Synced]])
        ->and($summary['as_of']->toDateString())->toBe('2026-11-30');
});

it('copies the engagement the sync kept on posts into figures read from the platform', function () {
    $migration = include database_path('migrations/2026_12_17_061016_create_publication_insights_table.php');
    $migration->down();
    $facebook = Publication::factory()->published()->create();
    $instagram = Publication::factory()->published()->create();
    $unmeasured = Publication::factory()->published()->create();
    DB::table('publications')->where('id', $facebook->id)->update(['metrics' => json_encode(['reactions' => 12, 'comments' => 3, 'shares' => 2]), 'metrics_updated_at' => '2026-12-10 22:00:00']);
    DB::table('publications')->where('id', $instagram->id)->update(['metrics' => json_encode(['likes' => 40, 'comments' => 5]), 'metrics_updated_at' => '2026-12-11 22:00:00']);
    DB::table('publications')->where('id', $unmeasured->id)->update(['metrics' => json_encode([]), 'metrics_updated_at' => '2026-12-11 22:00:00']);

    $migration->up();

    expect($facebook->insights()->sole())->source->toBe(InsightSource::Synced)->likes->toBe(12)->comments->toBe(3)->shares->toBe(2)->reach->toBeNull()
        ->and($facebook->insights()->sole()->as_of->toDateString())->toBe('2026-12-10')
        ->and($instagram->insights()->sole())->likes->toBe(40)->comments->toBe(5)->shares->toBeNull()
        ->and($unmeasured->insights()->exists())->toBeFalse()
        ->and(DB::table('publications')->where('id', $facebook->id)->value('metrics'))->not->toBeNull();
});
