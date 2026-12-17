<?php

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use App\Enums\Integration;
use App\Enums\Plan;
use App\Enums\SeoDevice;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\HttpCallLog;
use App\Models\Organization;
use App\Models\SeoCompetitor;
use App\Models\SeoCompetitorRanking;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Monitoring\AlertManager;
use App\Services\Seo\DataForSeoRankProvider;
use App\Services\Seo\RankChecks;
use App\Services\Seo\RankProvider;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 11:00', 'Asia/Kolkata'));
    config([
        'fynnhub.seo.rank_daily_keywords' => 500,
        'fynnhub.seo.rank_depth' => 100,
        'fynnhub.seo.dataforseo.url' => 'https://api.dataforseo.com/v3',
        'fynnhub.seo.dataforseo.login' => 'fli-api-login',
        'fynnhub.seo.dataforseo.password' => 'fli-api-password',
    ]);
    app()->bind(RankProvider::class, DataForSeoRankProvider::class);
    $this->user = User::factory()->admin()->create();
    $this->project = SeoProject::factory()->checksRankings('India', 'hi')->create(['name' => 'Acme site', 'domain' => 'acme-lending.example']);
});

/**
 * DataForSEO's answer to a task_post: each check posted becomes a task
 * "task-{tag}", except those refused, listed in the order posted or the
 * reverse.
 *
 * @param  array<string, array{int, string}>  $refused  tag => status code and message
 */
function dataForSeoCreated(Request $request, array $refused = [], bool $reversed = false): PromiseInterface
{
    $tasks = [];

    foreach ($request->data() as $task) {
        [$code, $message] = $refused[(string) $task['tag']] ?? [20100, 'Task Created.'];
        $tasks[] = [
            'id' => $code === 20100 ? 'task-'.$task['tag'] : '12170635-1535-0066-0000-000000000000',
            'status_code' => $code,
            'status_message' => $message,
            'time' => '0.0049 sec.',
            'cost' => $code === 20100 ? 0.0006 : 0,
            'result_count' => 0,
            'path' => ['v3', 'serp', 'google', 'organic', 'task_post'],
            'data' => ['api' => 'serp', 'function' => 'task_post', 'se' => 'google', 'se_type' => 'organic', ...$task],
            'result' => null,
        ];
    }

    return Http::response(['version' => '0.1.20261201', 'status_code' => 20000, 'status_message' => 'Ok.', 'time' => '0.0832 sec.', 'cost' => 0.0012, 'tasks_count' => count($tasks), 'tasks_error' => count($refused), 'tasks' => $reversed ? array_reverse($tasks) : $tasks]);
}

/**
 * DataForSEO's answer to a task_get for a task that has no result.
 */
function dataForSeoTask(int $code, string $message): PromiseInterface
{
    return Http::response(['version' => '0.1.20261201', 'status_code' => 20000, 'status_message' => 'Ok.', 'time' => '0.0211 sec.', 'cost' => 0, 'tasks_count' => 1, 'tasks_error' => 1, 'tasks' => [
        ['id' => 'task-1', 'status_code' => $code, 'status_message' => $message, 'time' => '0.0102 sec.', 'cost' => 0, 'result_count' => 0, 'path' => ['v3', 'serp', 'google', 'organic', 'task_get', 'regular', 'task-1'], 'data' => [], 'result' => null],
    ]]);
}

/**
 * @return array{checked: int, sent: int, failed: int}
 */
function runRankChecks(SeoProject $project): array
{
    return app(RankChecks::class)->run($project->fresh());
}

it('sends each active keyword of a project with daily checks to DataForSEO, at most once a day', function () {
    $pune = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'personal loan pune']);
    $mumbai = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'gold loan', 'location' => 'Mumbai,Maharashtra,India', 'device' => SeoDevice::Mobile]);
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'old offer', 'is_active' => false]);
    Http::fake([
        'api.dataforseo.com/v3/serp/google/organic/task_post' => fn (Request $request) => dataForSeoCreated($request),
        'api.dataforseo.com/v3/serp/google/organic/task_get/regular/*' => dataForSeoTask(40602, 'Task In Queue.'),
    ]);

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 2, 'failed' => 0]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.dataforseo.com/v3/serp/google/organic/task_post'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('fli-api-login:fli-api-password'))
        && $request->data() === [
            ['keyword' => 'personal loan pune', 'location_name' => 'India', 'language_code' => 'hi', 'device' => 'desktop', 'depth' => 100, 'tag' => (string) $pune->id],
            ['keyword' => 'gold loan', 'location_name' => 'Mumbai,Maharashtra,India', 'language_code' => 'hi', 'device' => 'mobile', 'depth' => 100, 'tag' => (string) $mumbai->id],
        ]);
    expect($pune->fresh())->rank_task_id->toBe('task-'.$pune->id)->rank_task_posted_at->toEqual(now())->rank_last_error->toBeNull()
        ->and($mumbai->fresh()->rank_task_id)->toBe('task-'.$mumbai->id)
        ->and(HttpCallLog::query()->sole())->integration->toBe(Integration::SeoData)->operation->toBe('rank_task_post')->successful->toBeTrue();

    $this->travel(1)->hour();

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 0, 'failed' => 0]);
    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === 'https://api.dataforseo.com/v3/serp/google/organic/task_get/regular/task-'.$pune->id);
});

it('matches each check DataForSEO took to its keyword by the keyword\'s tag, in whatever order the answer lists them', function () {
    $homeLoan = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'home loan']);
    $carLoan = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'car loan']);
    Http::fake(['api.dataforseo.com/v3/serp/google/organic/task_post' => fn (Request $request) => dataForSeoCreated($request, reversed: true)]);

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 2, 'failed' => 0])
        ->and($homeLoan->fresh()->rank_task_id)->toBe('task-'.$homeLoan->id)
        ->and($carLoan->fresh()->rank_task_id)->toBe('task-'.$carLoan->id);
});

it('reads back a finished check: the site\'s best organic position and page, and each competitor\'s, on the day it was checked there', function () {
    $keyword = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'personal loan pune', 'rank_task_id' => '12170635-1535-0066-0000-5e2f1c3d7a01', 'rank_task_posted_at' => now()->subHours(5)]);
    $rival = SeoCompetitor::factory()->create(['seo_project_id' => $this->project->id, 'domain' => 'bright-finance.example']);
    $absent = SeoCompetitor::factory()->create(['seo_project_id' => $this->project->id, 'domain' => 'quiet-lender.example']);
    Http::fake(['api.dataforseo.com/v3/serp/google/organic/task_get/regular/12170635-1535-0066-0000-5e2f1c3d7a01' => Http::response(jsonFixture('dataforseo/task_get_regular'))]);

    expect(runRankChecks($this->project))->toBe(['checked' => 1, 'sent' => 0, 'failed' => 0])
        ->and(SeoRanking::query()->sole())
        ->seo_keyword_id->toBe($keyword->id)
        ->date->toDateString()->toBe('2026-12-16')
        ->position->toBe(3.0)
        ->url->toBe('https://www.acme-lending.example/personal-loan-pune')
        ->source->toBe('dataforseo')
        ->and(SeoCompetitorRanking::query()->where('seo_competitor_id', $rival->id)->sole())
        ->position->toBe(1.0)
        ->url->toBe('https://www.bright-finance.example/personal-loan/pune')
        ->date->toDateString()->toBe('2026-12-16')
        ->and(SeoCompetitorRanking::query()->where('seo_competitor_id', $absent->id)->sole())->position->toBeNull()->url->toBeNull()
        ->and($keyword->fresh())->rank_task_id->toBeNull()->rank_checked_at->toEqual(now())->rank_last_error->toBeNull();
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Basic '.base64_encode('fli-api-login:fli-api-password')));
    expect(HttpCallLog::query()->sole())->operation->toBe('rank_task_get')->successful->toBeTrue();
});

it('keeps a checked position next to the imported one for the same day', function () {
    $keyword = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-1', 'rank_task_posted_at' => now()->subHour()]);
    SeoRanking::query()->create(['seo_keyword_id' => $keyword->id, 'date' => CarbonImmutable::parse('2026-12-16'), 'position' => 7, 'source' => SeoRanking::SourceImport]);
    Http::fake(['api.dataforseo.com/*' => Http::response(jsonFixture('dataforseo/task_get_regular'))]);

    runRankChecks($this->project);

    expect(SeoRanking::query()->orderBy('source')->pluck('position', 'source')->all())->toBe(['dataforseo' => 3.0, 'import' => 7.0]);
});

it('counts a subdomain of the site as the site, whatever the case of the domain', function (array $replace, float $position, string $url) {
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-1', 'rank_task_posted_at' => now()->subHour()]);
    Http::fake(['api.dataforseo.com/*' => Http::response(jsonFixture('dataforseo/task_get_regular', $replace))]);

    runRankChecks($this->project);

    expect(SeoRanking::query()->sole())->position->toBe($position)->url->toBe($url);
})->with([
    'only on a subdomain' => [['"www.acme-lending.example"' => '"www.someone-else.example"'], 4.0, 'https://blog.acme-lending.example/loan-tips'],
    'in capitals' => [['"www.acme-lending.example"' => '"WWW.Acme-Lending.example"'], 3.0, 'https://www.acme-lending.example/personal-loan-pune'],
]);

it('records a keyword the site is not found for as not ranking on the day checked', function (Closure $answer, string $day) {
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-1', 'rank_task_posted_at' => now()->subHour()]);
    Http::fake(['api.dataforseo.com/*' => $answer]);

    expect(runRankChecks($this->project)['checked'])->toBe(1)
        ->and(SeoRanking::query()->sole())->position->toBeNull()->url->toBeNull()->date->toDateString()->toBe($day);
})->with([
    'not in the results' => [fn () => Http::response(jsonFixture('dataforseo/task_get_regular', ['acme-lending.example' => 'someone-else.example'])), '2026-12-16'],
    'no results at all' => [fn () => dataForSeoTask(40102, 'No Search Results.'), '2026-12-17'],
]);

it('leaves a check the provider is still running, and gives it up after three days', function (int $code, string $message) {
    $recent = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-recent', 'rank_task_posted_at' => now()->subDays(2)]);
    $stuck = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'is_active' => false, 'rank_task_id' => 'task-stuck', 'rank_task_posted_at' => now()->subDays(3)->subHour()]);
    Http::fake(['api.dataforseo.com/*' => dataForSeoTask($code, $message)]);

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 0, 'failed' => 1])
        ->and($recent->fresh())->rank_task_id->toBe('task-recent')->rank_last_error->toBeNull()
        ->and($stuck->fresh())->rank_task_id->toBeNull()->rank_last_error->toBe('The rank-check provider did not finish the check within 3 days.');
    Http::assertSentCount(2);
})->with([
    'handed to a worker' => [40601, 'Task Handed.'],
    'in the queue' => [40602, 'Task In Queue.'],
]);

it('keeps why the provider could not check a keyword, and sends it again the next day', function () {
    $keyword = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'location' => 'Atlantis', 'rank_task_id' => 'task-1', 'rank_task_posted_at' => now()->subHours(3)]);
    Http::fake([
        'api.dataforseo.com/v3/serp/google/organic/task_get/regular/task-1' => dataForSeoTask(40501, "Invalid Field: 'location_name'."),
        'api.dataforseo.com/v3/serp/google/organic/task_post' => fn (Request $request) => dataForSeoCreated($request),
    ]);

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 0, 'failed' => 1])
        ->and($keyword->fresh())->rank_task_id->toBeNull()->rank_last_error->toBe("DataForSEO could not check it (40501: Invalid Field: 'location_name'.).");
    Http::assertSentCount(1);

    $this->travelTo(CarbonImmutable::parse('2026-12-18 00:30', 'Asia/Kolkata'));

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 1, 'failed' => 0])
        ->and($keyword->fresh())->rank_task_id->toBe('task-'.$keyword->id)->rank_last_error->toBeNull();
});

it('keeps why the provider refused a check it was sent, and sends the others', function () {
    $taken = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'personal loan pune']);
    $refused = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'loan site:rival.example']);
    Http::fake(['api.dataforseo.com/v3/serp/google/organic/task_post' => fn (Request $request) => dataForSeoCreated($request, [(string) $refused->id => [40501, "Invalid Field: 'keyword'."]])]);

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 1, 'failed' => 1])
        ->and($taken->fresh()->rank_task_id)->toBe('task-'.$taken->id)
        ->and($refused->fresh())->rank_task_id->toBeNull()->rank_task_posted_at->toEqual(now())->rank_last_error->toBe("DataForSEO did not take the check (40501: Invalid Field: 'keyword'.).");
});

it('keeps why DataForSEO refused FLI\'s account, raises an alert, and keeps the checks as they were', function (Closure $answer, string $reason) {
    $waiting = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-1', 'rank_task_posted_at' => now()->subHour()]);
    $due = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id]);
    Http::fake(['api.dataforseo.com/*' => $answer]);

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 0, 'failed' => 0])
        ->and($this->project->fresh()->rank_last_error)->toBe($reason)
        ->and(Alert::query()->where('key', 'seo.rank_checks.'.$this->project->id)->sole())
        ->status->toBe(AlertStatus::Open)
        ->title->toBe('Keyword positions were not checked')
        ->message->toBe('Acme site: '.$reason)
        ->integration->toBe(Integration::SeoData)
        ->and($waiting->fresh()->rank_task_id)->toBe('task-1')
        ->and($due->fresh()->rank_task_posted_at)->toBeNull()
        ->and(HttpCallLog::query()->sole())->successful->toBeFalse()->error->toBe($reason);
})->with([
    'a wrong login without details' => [fn () => Http::response('', 401), "DataForSEO refused FLI's sign-in (401: no message). Check FLI_DATAFORSEO_LOGIN and FLI_DATAFORSEO_PASSWORD: the API login and API password from DataForSEO's API Access page."],
    'payment required' => [fn () => Http::response(['status_code' => 40200, 'status_message' => 'Payment Required.', 'tasks' => []]), "DataForSEO's account for FLI has no funds left (40200: Payment Required.). Add funds there; positions still come from imports meanwhile."],
    'payment required without details' => [fn () => Http::response('', 402), "DataForSEO's account for FLI has no funds left (402: no message). Add funds there; positions still come from imports meanwhile."],
    'a wrong login' => [fn () => Http::response(['status_code' => 40100, 'status_message' => 'You are not authorized to access this resource.', 'tasks' => []], 401), "DataForSEO refused FLI's sign-in (40100: You are not authorized to access this resource.). Check FLI_DATAFORSEO_LOGIN and FLI_DATAFORSEO_PASSWORD: the API login and API password from DataForSEO's API Access page."],
    'no funds left' => [fn () => Http::response(['status_code' => 40210, 'status_message' => "Insufficient Funds. Your account's balance is too low to complete this request.", 'tasks' => []], 402), "DataForSEO's account for FLI has no funds left (40210: Insufficient Funds. Your account's balance is too low to complete this request.). Add funds there; positions still come from imports meanwhile."],
    'the spending limit reached' => [fn () => Http::response(['status_code' => 40203, 'status_message' => 'The cost limit has been exceeded.', 'tasks' => []]), "DataForSEO's account for FLI has reached its spending limit (40203: The cost limit has been exceeded.). Raise the limit there; positions still come from imports meanwhile."],
    'too many requests' => [fn () => Http::response(['status_code' => 40202, 'status_message' => 'Rate-limit per minute has been exceeded.', 'tasks' => []], 429), 'DataForSEO could not answer now (40202: Rate-limit per minute has been exceeded.). It is tried again on the next run.'],
    'an internal error' => [fn () => Http::response(['status_code' => 50000, 'status_message' => 'Internal Error.', 'tasks' => []]), 'DataForSEO could not answer now (50000: Internal Error.). It is tried again on the next run.'],
    'a gateway error page' => [fn () => Http::response('<html>Bad gateway</html>', 502), 'DataForSEO could not answer now (502: no message). It is tried again on the next run.'],
    'no answer' => [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 'DataForSEO could not be reached (cURL error 28: Operation timed out). It is tried again on the next run.'],
    'a request it refused' => [fn () => Http::response(['status_code' => 40503, 'status_message' => 'POST Data Is Invalid.', 'tasks' => []], 400), 'DataForSEO refused the request (40503: POST Data Is Invalid.).'],
]);

it('resolves the alert and clears the reason once checks work again', function () {
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id]);
    $down = true;
    Http::fake(['api.dataforseo.com/*' => function (Request $request) use (&$down) {
        return $down ? Http::response(['status_code' => 50000, 'status_message' => 'Internal Error.', 'tasks' => []]) : dataForSeoCreated($request);
    }]);
    runRankChecks($this->project);
    $down = false;

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 1, 'failed' => 0])
        ->and($this->project->fresh()->rank_last_error)->toBeNull()
        ->and(Alert::query()->where('key', 'seo.rank_checks.'.$this->project->id)->sole()->status)->toBe(AlertStatus::Resolved);
});

it('reads at most a day\'s allowance of waiting checks in one run, those sent longest ago first', function () {
    config(['fynnhub.seo.rank_daily_keywords' => 2]);
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-first', 'rank_task_posted_at' => now()->subHours(3)]);
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-third', 'rank_task_posted_at' => now()->subHour()]);
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_id' => 'task-second', 'rank_task_posted_at' => now()->subHours(2)]);
    Http::fake(['api.dataforseo.com/*' => dataForSeoTask(40602, 'Task In Queue.')]);

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 0, 'failed' => 0])
        ->and(collect(Http::recorded())->map(fn (array $pair): string => $pair[0]->url())->all())->toBe([
            'https://api.dataforseo.com/v3/serp/google/organic/task_get/regular/task-first',
            'https://api.dataforseo.com/v3/serp/google/organic/task_get/regular/task-second',
        ]);
});

it('sends an organization\'s keywords up to the daily allowance, those checked longest ago first', function () {
    config(['fynnhub.seo.rank_daily_keywords' => 3]);
    SeoKeyword::factory()->create(['seo_project_id' => SeoProject::factory()->checksRankings()->create()->id, 'rank_task_posted_at' => now()->subHour(), 'rank_checked_at' => now()]);
    $lastWeek = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_posted_at' => now()->subWeek(), 'rank_checked_at' => now()->subWeek()]);
    $yesterday = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'rank_task_posted_at' => now()->subDay(), 'rank_checked_at' => now()->subDay()]);
    $never = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id]);
    Http::fake(['api.dataforseo.com/v3/serp/google/organic/task_post' => fn (Request $request) => dataForSeoCreated($request)]);

    expect(runRankChecks($this->project))->toBe(['checked' => 0, 'sent' => 2, 'failed' => 0])
        ->and($yesterday->fresh()->rank_task_id)->toBeNull();
    Http::assertSent(fn (Request $request): bool => array_column($request->data(), 'tag') === [(string) $never->id, (string) $lastWeek->id]);

    expect(runRankChecks(SeoProject::factory()->checksRankings()->create()))->toBe(['checked' => 0, 'sent' => 0, 'failed' => 0]);
    Http::assertSentCount(1);
});

it('checks nothing for a project without daily checks', function (Closure $project) {
    $project = $project();
    SeoKeyword::factory()->create(['seo_project_id' => $project->id]);
    Http::fake();

    expect(runRankChecks($project))->toBe(['checked' => 0, 'sent' => 0, 'failed' => 0]);
    Http::assertNothingSent();
})->with([
    'checks not turned on' => fn () => SeoProject::factory()->create(),
    'a project switched off' => fn () => SeoProject::factory()->checksRankings()->create(['is_active' => false]),
    'no rank-check provider set up' => function () {
        app()->offsetUnset(RankProvider::class);

        return test()->project;
    },
]);

it('turns daily checks on for a place and language, or moves them, and off again keeping the positions', function () {
    $project = SeoProject::factory()->checksRankings('Bombay', 'en')->create(['domain' => 'bright.example', 'rank_last_error' => 'DataForSEO did not take the check (40501: Invalid Field: \'location_name\'.).']);

    app(RankChecks::class)->enable($project, ' Mumbai , Maharashtra , India ', ' en ', $this->user);

    expect($project->fresh())->rank_location->toBe('Mumbai,Maharashtra,India')->rank_language->toBe('en')->rank_last_error->toBeNull()->checksRankings()->toBeTrue()
        ->and(AuditLog::query()->where('action', 'seo_project.rank_checks_on')->sole())->description->toBe('Daily position checks of bright.example in Mumbai,Maharashtra,India (en)')->user_id->toBe($this->user->id);

    $waiting = SeoKeyword::factory()->create(['seo_project_id' => $project->id, 'rank_task_id' => 'task-1', 'rank_task_posted_at' => now()]);
    SeoRanking::query()->create(['seo_keyword_id' => $waiting->id, 'date' => CarbonImmutable::parse('2026-12-16'), 'position' => 4, 'source' => 'dataforseo']);
    $project->forceFill(['rank_last_error' => 'DataForSEO could not answer now.'])->save();
    app(AlertManager::class)->raise('seo.rank_checks.'.$project->id, AlertSeverity::Warning, 'Keyword positions were not checked', 'Down');

    app(RankChecks::class)->disable($project->fresh(), $this->user);

    expect($project->fresh())->checksRankings()->toBeFalse()->rank_location->toBeNull()->rank_last_error->toBeNull()
        ->and($waiting->fresh()->rank_task_id)->toBeNull()
        ->and(SeoRanking::query()->count())->toBe(1)
        ->and(Alert::query()->where('key', 'seo.rank_checks.'.$project->id)->sole()->status)->toBe(AlertStatus::Resolved)
        ->and(AuditLog::query()->where('action', 'seo_project.rank_checks_off')->sole()->description)->toBe('Daily position checks of bright.example stopped');
});

it('refuses daily checks it cannot run, and changes nothing', function (Closure $project, string $location, string $language, string $field, string $message) {
    $project = $project();

    expect(fn () => app(RankChecks::class)->enable($project, $location, $language, $this->user))
        ->toThrow(fn (ValidationException $exception) => expect($exception->errors()[$field] ?? null)->toBe([$message]));
    expect($project->fresh()->checksRankings())->toBeFalse();
})->with([
    'no place' => [fn () => SeoProject::factory()->create(), '', 'en', 'rank_location', 'Enter the place as the rank-check provider names it, such as India or Mumbai,Maharashtra,India.'],
    'an address instead of a place' => [fn () => SeoProject::factory()->create(), 'https://maps.example/pune', 'en', 'rank_location', 'Enter the place as the rank-check provider names it, such as India or Mumbai,Maharashtra,India.'],
    'a language name instead of its code' => [fn () => SeoProject::factory()->create(), 'India', 'English', 'rank_language', 'Enter the language code of the searches, such as en or hi.'],
    'a project switched off' => [fn () => SeoProject::factory()->create(['is_active' => false]), 'India', 'en', 'rank_location', 'This project is switched off.'],
    'no rank-check provider set up' => [function () {
        app()->offsetUnset(RankProvider::class);

        return SeoProject::factory()->create();
    }, 'India', 'en', 'rank_location', 'Daily position checks are not set up on this FLI server: positions come from imports.'],
]);

it('checks every project with daily checks whose plan includes SEO', function () {
    $trial = Organization::factory()->plan(Plan::Trial)->create();
    TenantContext::run($trial, fn (): SeoKeyword => SeoKeyword::factory()->create(['seo_project_id' => SeoProject::factory()->checksRankings()->create()->id]));
    SeoKeyword::factory()->create(['seo_project_id' => SeoProject::factory()->checksRankings()->create(['is_active' => false])->id]);
    SeoKeyword::factory()->create(['seo_project_id' => SeoProject::factory()->create()->id]);
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id]);
    Http::fake(['api.dataforseo.com/v3/serp/google/organic/task_post' => fn (Request $request) => dataForSeoCreated($request)]);

    $this->artisan('fynnhub:seo-rankings')
        ->expectsOutputToContain('Acme site: 0 positions read, 1 check sent, 0 failed.')
        ->doesntExpectOutputToContain('Acme website')
        ->assertSuccessful();

    Http::assertSentCount(1);
});

it('says which projects could not be checked', function () {
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id]);
    Http::fake(['api.dataforseo.com/*' => Http::response(['status_code' => 40210, 'status_message' => 'Insufficient Funds.', 'tasks' => []], 402)]);

    $this->artisan('fynnhub:seo-rankings')
        ->expectsOutputToContain("Acme site: DataForSEO's account for FLI has no funds left (40210: Insufficient Funds.).")
        ->assertSuccessful();
});

it('checks nothing while no rank-check provider is set up', function () {
    app()->offsetUnset(RankProvider::class);
    Http::fake();

    $this->artisan('fynnhub:seo-rankings')->expectsOutputToContain('No rank-check provider is configured; positions come from imports.')->assertSuccessful();

    Http::assertNothingSent();
});

it('uses DataForSEO once the owner chooses it as the rank-check provider, and none otherwise', function (?string $chosen, bool $bound) {
    app()->offsetUnset(RankProvider::class);
    config(['fynnhub.seo.rank_provider' => $chosen]);

    (new AppServiceProvider(app()))->register();

    expect(app()->bound(RankProvider::class))->toBe($bound);

    if ($bound) {
        expect(app(RankProvider::class))->toBeInstanceOf(DataForSeoRankProvider::class);
    }
})->with([
    'DataForSEO' => ['dataforseo', true],
    'none chosen' => [null, false],
    'a provider FLI has no adapter for' => ['semrush', false],
]);
