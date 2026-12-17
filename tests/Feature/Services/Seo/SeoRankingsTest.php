<?php

use App\Enums\SeoDevice;
use App\Models\AuditLog;
use App\Models\SeoCompetitor;
use App\Models\SeoCompetitorRanking;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\User;
use App\Services\Seo\SeoProjects;
use App\Services\Seo\SeoRankingImporter;
use App\Services\Seo\SeoRankingReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00'));
    $this->user = User::factory()->admin()->create();
    $this->project = SeoProject::factory()->create(['domain' => 'acme.test']);
});

/**
 * Write a rankings CSV and import it.
 *
 * @param  list<list<string>>  $rows  the first row holds the headers
 * @return array{imported: int, keywords_added: int, failed: int, errors: list<array{row: int, message: string}>}
 */
function importRankings(array $rows, string $name = 'rankings.csv', ?SeoCompetitor $competitor = null): array
{
    $path = tempnam(sys_get_temp_dir(), 'rank');
    $handle = fopen($path, 'w');

    foreach ($rows as $row) {
        fputcsv($handle, $row, escape: '');
    }

    fclose($handle);

    try {
        return app(SeoRankingImporter::class)->import(test()->project, $path, $name, test()->user, $competitor);
    } finally {
        unlink($path);
    }
}

function rankOn(SeoKeyword $keyword, string $date, ?float $position, ?string $url = null): SeoRanking
{
    return SeoRanking::query()->create(['seo_keyword_id' => $keyword->id, 'date' => CarbonImmutable::parse($date), 'position' => $position, 'url' => $url, 'source' => SeoRanking::SourceImport]);
}

function rivalRankOn(SeoCompetitor $competitor, SeoKeyword $keyword, string $date, ?float $position): SeoCompetitorRanking
{
    return SeoCompetitorRanking::query()->create(['seo_competitor_id' => $competitor->id, 'seo_keyword_id' => $keyword->id, 'date' => CarbonImmutable::parse($date), 'position' => $position]);
}

it('imports a rank tracker export, tracking the new keywords', function () {
    $result = importRankings([
        ['Keyword', 'Position', 'Date', 'URL', 'Search Volume', 'Device', 'Location'],
        ['Home Loan Rates ', '3', '2026-12-10', 'https://acme.test/rates', '2,400', 'Desktop', 'Mumbai'],
        ['home loan rates', '5', '2026-12-10', 'https://acme.test/rates', '1,300', 'Mobile', 'Mumbai'],
        ['loan eligibility', '>100', '2026-12-10', '', '', '', ''],
        ['emi calculator', 'Not ranking', '', '', '', 'smartphone', ''],
    ]);

    expect($result)->toMatchArray(['imported' => 4, 'keywords_added' => 4, 'failed' => 0]);

    $desktop = SeoKeyword::query()->where('keyword', 'home loan rates')->where('device', SeoDevice::Desktop)->sole();

    expect($desktop)->location->toBe('Mumbai')->target_url->toBe('https://acme.test/rates')
        ->and($desktop->latestRanking)->position->toBe(3.0)->search_volume->toBe(2400)
        ->and($desktop->latestRanking->date->toDateString())->toBe('2026-12-10')
        ->and(SeoKeyword::query()->where('keyword', 'loan eligibility')->sole()->latestRanking->position)->toBeNull()
        ->and(SeoKeyword::query()->where('keyword', 'emi calculator')->sole())
        ->device->toBe(SeoDevice::Mobile)
        ->latestRanking->date->toDateString()->toBe('2026-12-14')
        ->and(AuditLog::query()->where('action', 'seo_rankings.imported')->sole()->properties)->toMatchArray(['imported' => 4, 'failed' => 0]);
});

it('reads Search Console\'s average positions', function () {
    $result = importRankings([['Top queries', 'Clicks', 'Impressions', 'CTR', 'Position'], ['home loan', '120', '4000', '3%', '4.27']]);

    expect($result['imported'])->toBe(1)
        ->and(SeoRanking::query()->sole()->position)->toBe(4.3);
});

it('replaces a keyword\'s position for a day when imported again, keeping what the new file lacks', function () {
    importRankings([['Keyword', 'Position', 'Date', 'URL', 'Volume'], ['home loan', '8', '2026-12-10', 'https://acme.test/loans', '900']]);
    $result = importRankings([['Keyword', 'Position', 'Date'], ['home loan', '6', '10/12/2026']]);

    expect($result)->toMatchArray(['imported' => 1, 'keywords_added' => 0])
        ->and(SeoRanking::query()->sole())->position->toBe(6.0)->url->toBe('https://acme.test/loans')->search_volume->toBe(900);

    importRankings([['Keyword', 'Position', 'Date', 'URL'], ['home loan', '5', '2026-12-10', '']]);

    expect(SeoRanking::query()->sole())->position->toBe(5.0)->url->toBeNull()->search_volume->toBe(900);
});

it('keeps keywords already tracked as they are', function () {
    $keyword = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'home loan', 'target_url' => 'https://acme.test/home-loan']);

    importRankings([['Keyword', 'Position', 'URL'], ['home loan', '12', 'https://acme.test/blog']]);

    expect($keyword->fresh()->target_url)->toBe('https://acme.test/home-loan')
        ->and($keyword->latestRanking->url)->toBe('https://acme.test/blog');
});

it('reports the rows it cannot import and imports the rest', function (array $row, string $message) {
    $result = importRankings([['Keyword', 'Position', 'Date'], ['home loan', '2', '2026-12-01'], $row]);

    expect($result)->toMatchArray(['imported' => 1, 'failed' => 1])
        ->and($result['errors'])->toBe([['row' => 3, 'message' => $message]]);
})->with([
    'no keyword' => [['', '4', '2026-12-01'], 'No keyword.'],
    'not a date' => [['loan', '4', 'yesterday'], '"yesterday" is not a date.'],
    'future date' => [['loan', '4', '2026-12-15'], '2026-12-15 is in the future.'],
    'position zero' => [['loan', '0', '2026-12-01'], '"0" is not a position.'],
    'position past 1000' => [['loan', '1001', '2026-12-01'], '"1001" is not a position.'],
    'not a position' => [['loan', 'first', '2026-12-01'], '"first" is not a position.'],
]);

it('refuses a file without a keyword or a position column', function (array $headers) {
    expect(fn () => importRankings([$headers, ['home loan', '3']]))->toThrow(ValidationException::class, 'needs a keyword column');
})->with([
    'no position' => [['Keyword', 'Volume']],
    'no keyword' => [['Phrase', 'Position']],
]);

it('refuses a file that is not a spreadsheet or too long', function () {
    expect(fn () => importRankings([['Keyword', 'Position']], 'rankings.pdf'))->toThrow(ValidationException::class, 'CSV or Excel');

    config(['fynnhub.seo.ranking_import_max_rows' => 2]);

    expect(fn () => importRankings([['Keyword', 'Position'], ['a', '1'], ['b', '2'], ['c', '3']]))->toThrow(ValidationException::class, 'more than 2 rows')
        ->and(SeoKeyword::query()->count())->toBe(0);
});

it('reports each keyword\'s position and its change since a week earlier', function () {
    $climbing = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'b climbing']);
    rankOn($climbing, '2026-11-20', 9);
    rankOn($climbing, '2026-12-01', 14);
    rankOn($climbing, '2026-12-06', 2);
    rankOn($climbing, '2026-12-12', 4, 'https://acme.test/b');
    $new = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'a new']);
    rankOn($new, '2026-12-12', 30);
    rankOn($new, '2026-12-05', 35);
    $recent = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'e recent']);
    rankOn($recent, '2026-12-08', 40);
    rankOn($recent, '2026-12-12', 20);
    $lost = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'c lost']);
    rankOn($lost, '2026-12-01', 50);
    rankOn($lost, '2026-12-10', null);
    SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'd untracked', 'is_active' => false]);

    $report = app(SeoRankingReport::class)->keywords($this->project)->keyBy('keyword');

    expect($report->keys()->all())->toBe(['a new', 'b climbing', 'c lost', 'e recent'])
        ->and($report['b climbing'])->toMatchArray(['position' => 4.0, 'previous' => 14.0, 'change' => 10.0, 'best' => 2.0, 'date' => '2026-12-12', 'url' => 'https://acme.test/b'])
        ->and($report['a new'])->toMatchArray(['position' => 30.0, 'previous' => 35.0, 'change' => 5.0])
        ->and($report['e recent'])->toMatchArray(['position' => 20.0, 'previous' => null, 'change' => null])
        ->and($report['c lost'])->toMatchArray(['position' => null, 'previous' => 50.0, 'change' => null, 'best' => 50.0]);
});

it('counts keywords in each band of the results', function () {
    $keywords = collect([1.0, 3.0, 3.4, 4.0, 10.0, 10.6, 20.0, 21.0, 50.0, 51.0, 100.0, 100.4, 101.0, null])->map(fn (?float $position): array => ['position' => $position]);

    expect(app(SeoRankingReport::class)->bands($keywords))->toBe([
        'top_3' => 3,
        'top_10' => 2,
        'top_20' => 2,
        'top_50' => 2,
        'top_100' => 3,
        'not_ranking' => 2,
    ]);
});

it('puts keywords in the group a file names, the first of its tags', function () {
    $regrouped = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'rates', 'group' => 'Old']);
    $kept = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'emi', 'group' => 'Calculators']);

    importRankings([
        ['Keyword', 'Position', 'Tags'],
        ['home loan', '4', 'Loans, Home ; Brand'],
        ['loan eligibility', '9', ''],
        ['rates', '6', 'Rates'],
        ['emi', '12', ''],
    ]);

    expect(SeoKeyword::query()->pluck('group', 'keyword')->all())->toEqualCanonicalizing([
        'home loan' => 'Loans',
        'loan eligibility' => null,
        'rates' => 'Rates',
        'emi' => 'Calculators',
    ])
        ->and($regrouped->fresh()->group)->toBe('Rates')
        ->and($kept->fresh()->group)->toBe('Calculators');
});

it('imports a competitor\'s positions on the client\'s keywords, apart from the client\'s own', function () {
    $rival = SeoCompetitor::factory()->create(['seo_project_id' => $this->project->id, 'domain' => 'rival.test']);
    $tracked = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'home loan']);

    $result = importRankings([
        ['Keyword', 'Position', 'Date', 'URL'],
        ['home loan', '2', '2026-12-10', 'https://rival.test/loans'],
        ['loan against property', '7', '2026-12-10', 'https://rival.test/lap'],
    ], competitor: $rival);
    importRankings([['Keyword', 'Position', 'Date'], ['home loan', '3', '2026-12-10']], competitor: $rival);

    $added = SeoKeyword::query()->where('keyword', 'loan against property')->sole();

    expect($result)->toMatchArray(['imported' => 2, 'keywords_added' => 1, 'failed' => 0])
        ->and(SeoRanking::query()->count())->toBe(0)
        ->and($added->target_url)->toBeNull()
        ->and(SeoCompetitorRanking::query()->where('seo_keyword_id', $tracked->id)->sole())
        ->position->toBe(3.0)->url->toBe('https://rival.test/loans')->seo_competitor_id->toBe($rival->id)
        ->and(AuditLog::query()->where('action', 'seo_rankings.imported')->first()->description)
        ->toBe('Rankings imported for rival.test, a competitor of acme.test: 2 positions, 1 new keywords');

    $elsewhere = SeoCompetitor::factory()->create();

    expect(fn () => importRankings([['Keyword', 'Position'], ['home loan', '1']], competitor: $elsewhere))
        ->toThrow(ValidationException::class, 'Choose a competitor of this site.')
        ->and(SeoCompetitorRanking::query()->where('seo_competitor_id', $elsewhere->id)->exists())->toBeFalse();
});

it('compares the site with its competitors on the tracked keywords', function () {
    $rival = SeoCompetitor::factory()->create(['seo_project_id' => $this->project->id, 'domain' => 'rival.test', 'name' => 'Rival']);
    $other = SeoCompetitor::factory()->create(['seo_project_id' => $this->project->id, 'domain' => 'other.test']);
    $loan = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'loan']);
    $rates = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'rates']);
    $emi = SeoKeyword::factory()->create(['seo_project_id' => $this->project->id, 'keyword' => 'emi']);
    rankOn($loan, '2026-12-12', 5);
    rankOn($rates, '2026-12-12', 12.6);
    rankOn($emi, '2026-12-12', null);
    rivalRankOn($rival, $loan, '2026-12-01', 9);
    rivalRankOn($rival, $loan, '2026-12-12', 2);
    rivalRankOn($rival, $rates, '2026-12-12', 13.4);
    rivalRankOn($rival, $emi, '2026-12-12', 40);
    rivalRankOn($other, $loan, '2026-12-12', 8);

    $report = app(SeoRankingReport::class);
    $keywords = $report->keywords($this->project);

    expect($keywords->keyBy('keyword')['loan']['competitors'])->toBe([$rival->id => 2.0, $other->id => 8.0])
        ->and($report->competition($this->project, $keywords))->toBe([
            ['competitor_id' => null, 'label' => 'acme.test (this site)', 'keywords' => 3, 'ranking' => 2, 'top_3' => 0, 'top_10' => 1, 'average' => 9.0, 'ahead' => null],
            ['competitor_id' => $other->id, 'label' => 'other.test', 'keywords' => 3, 'ranking' => 1, 'top_3' => 0, 'top_10' => 1, 'average' => 8.0, 'ahead' => 0],
            ['competitor_id' => $rival->id, 'label' => 'Rival (rival.test)', 'keywords' => 3, 'ranking' => 3, 'top_3' => 1, 'top_10' => 1, 'average' => 18.3, 'ahead' => 2],
        ])
        ->and($report->keywords($this->project, CarbonImmutable::parse('2026-12-05'))->keyBy('keyword')['loan']['competitors'])->toBe([$rival->id => 9.0]);
});

it('sums up the keywords of each group', function () {
    $keywords = collect([
        ['group' => 'Loans', 'position' => 2.0],
        ['group' => 'Loans', 'position' => 8.4],
        ['group' => 'Loans', 'position' => null],
        ['group' => null, 'position' => 30.0],
    ]);

    expect(app(SeoRankingReport::class)->groups($keywords)->all())->toBe([
        ['group' => 'Loans', 'keywords' => 3, 'ranking' => 2, 'top_3' => 1, 'top_10' => 2, 'average' => 5.0],
        ['group' => null, 'keywords' => 1, 'ranking' => 1, 'top_3' => 0, 'top_10' => 0, 'average' => 30.0],
    ]);
});

it('adds a competitor by its domain', function () {
    $competitor = app(SeoProjects::class)->addCompetitor($this->project, ' https://WWW.Rival.test/loans ', ' Rival Loans ', $this->user);

    expect($competitor->only(['seo_project_id', 'workspace_id', 'domain', 'name']))->toBe([
        'seo_project_id' => $this->project->id,
        'workspace_id' => $this->project->workspace_id,
        'domain' => 'rival.test',
        'name' => 'Rival Loans',
    ])
        ->and(AuditLog::query()->where('action', 'seo_competitor.added')->sole()->description)->toBe('rival.test added as a competitor of acme.test');
});

it('refuses a competitor that is no domain, the site itself, already added or one too many', function (string $domain, string $message) {
    config(['fynnhub.seo.max_competitors' => 2]);
    SeoCompetitor::factory()->create(['seo_project_id' => $this->project->id, 'domain' => 'rival.test']);

    if ($domain === 'third.test') {
        SeoCompetitor::factory()->create(['seo_project_id' => $this->project->id, 'domain' => 'second.test']);
    }

    expect(fn () => app(SeoProjects::class)->addCompetitor($this->project, $domain, null, $this->user))->toThrow(ValidationException::class, $message)
        ->and(SeoCompetitor::query()->where('domain', $domain)->where('seo_project_id', $this->project->id)->exists())->toBe($domain === 'rival.test');
})->with([
    'not a domain' => ['rival', 'Enter the competitor\'s domain, such as rival.com.'],
    'an address' => ['192.168.1.1', 'Enter the competitor\'s domain, such as rival.com.'],
    'the site itself' => ['www.acme.test', 'This is the site itself.'],
    'already added' => ['RIVAL.test', 'rival.test is already a competitor of this site.'],
    'one too many' => ['third.test', 'A site can be compared with 2 competitors at most.'],
]);
