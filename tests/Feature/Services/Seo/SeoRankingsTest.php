<?php

use App\Enums\SeoDevice;
use App\Models\AuditLog;
use App\Models\SeoKeyword;
use App\Models\SeoProject;
use App\Models\SeoRanking;
use App\Models\User;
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
function importRankings(array $rows, string $name = 'rankings.csv'): array
{
    $path = tempnam(sys_get_temp_dir(), 'rank');
    $handle = fopen($path, 'w');

    foreach ($rows as $row) {
        fputcsv($handle, $row, escape: '');
    }

    fclose($handle);

    try {
        return app(SeoRankingImporter::class)->import(test()->project, $path, $name, test()->user);
    } finally {
        unlink($path);
    }
}

function rankOn(SeoKeyword $keyword, string $date, ?float $position, ?string $url = null): SeoRanking
{
    return SeoRanking::query()->create(['seo_keyword_id' => $keyword->id, 'date' => CarbonImmutable::parse($date), 'position' => $position, 'url' => $url, 'source' => SeoRanking::SourceImport]);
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
