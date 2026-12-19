<?php

use App\Enums\AdDataSource;
use App\Enums\ImportStatus;
use App\Models\AdAccount;
use App\Models\AdSpendImport;
use App\Models\AdSpendSnapshot;
use App\Models\User;
use App\Services\Ads\AdSpendFields;
use App\Services\Ads\AdSpendImportManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->admin()->create();
    $this->account = AdAccount::factory()->create(['currency' => 'INR']);
    $this->manager = app(AdSpendImportManager::class);
});

/**
 * Store a spend export as the panel's upload field would and register it.
 *
 * @param  list<list<string>>  $rows  the first row holds the headers
 */
function spendFile(array $rows, string $name = 'spend.csv', ?AdAccount $account = null): AdSpendImport
{
    $path = 'ad-spend-imports/'.test()->organization->id.'/'.uniqid().'.csv';
    $handle = fopen('php://temp', 'r+');

    foreach ($rows as $row) {
        fputcsv($handle, $row, escape: '');
    }

    rewind($handle);
    Storage::disk('local')->put($path, stream_get_contents($handle));

    return test()->manager->prepare($path, $name, $account ?? test()->account, test()->user);
}

/**
 * Import a file with the guessed mapping.
 *
 * @param  list<list<string>>  $rows
 */
function importSpend(array $rows, array $mapping = []): AdSpendImport
{
    $import = spendFile($rows);
    test()->manager->start($import, [...(array) $import->column_map, ...$mapping], test()->user);

    return $import->fresh();
}

it('recognises the columns of Meta, Google and LinkedIn exports', function (array $headers, array $expected) {
    expect(AdSpendFields::guess($headers))->toMatchArray($expected);
})->with([
    'Meta Ads Manager' => [['Reporting starts', 'Reporting ends', 'Campaign name', 'Campaign ID', 'Amount spent (INR)', 'Impressions', 'Link clicks', 'Results'], ['date' => 'Reporting starts', 'campaign_name' => 'Campaign name', 'campaign_id' => 'Campaign ID', 'spend' => 'Amount spent (INR)', 'impressions' => 'Impressions', 'clicks' => 'Link clicks', 'leads' => 'Results']],
    'Google Ads' => [['Day', 'Campaign', 'Campaign ID', 'Currency code', 'Cost', 'Impr.', 'Clicks', 'Conversions'], ['date' => 'Day', 'campaign_name' => 'Campaign', 'campaign_id' => 'Campaign ID', 'currency' => 'Currency code', 'spend' => 'Cost', 'impressions' => 'Impr.', 'clicks' => 'Clicks', 'leads' => 'Conversions']],
    'LinkedIn' => [['Start Date (in UTC)', 'Campaign Name', 'Campaign ID', 'Total Spent', 'Impressions', 'Clicks', 'Leads'], ['date' => 'Start Date (in UTC)', 'campaign_name' => 'Campaign Name', 'spend' => 'Total Spent', 'leads' => 'Leads']],
    'Meta Ads Manager by ad' => [['Day', 'Campaign name', 'Ad set name', 'Ad set ID', 'Ad name', 'Ad ID', 'Amount spent (INR)'], ['campaign_name' => 'Campaign name', 'adset_name' => 'Ad set name', 'adset_id' => 'Ad set ID', 'ad_name' => 'Ad name', 'ad_id' => 'Ad ID']],
    'Google Ads by ad group' => [['Day', 'Campaign', 'Ad group', 'Ad group ID', 'Cost'], ['campaign_name' => 'Campaign', 'adset_name' => 'Ad group', 'adset_id' => 'Ad group ID']],
]);

it('imports daily spend per campaign, ad set and ad, adding up rows of the same day and ad', function () {
    $import = importSpend([
        ['Reporting starts', 'Campaign name', 'Campaign ID', 'Ad set name', 'Ad name', 'Placement', 'Amount spent (INR)', 'Impressions', 'Link clicks', 'Results'],
        ['', '', '', '', '', '', '5,500.00', '90000', '1800', '40'],
        ['2026-12-01', 'Home loan leads', '120001', 'Salaried 25-45', 'Ad A', 'Feed', '1,200.50', '20000', '400', '10'],
        ['2026-12-01', 'Home loan leads', '120001', 'Salaried 25-45', 'Ad A', 'Stories', '99.50', '1000', '20', '1'],
        ['2026-12-01', 'Home loan leads', '120001', 'Salaried 25-45', 'Ad B', 'Feed', '700', '9000', '180', '4'],
        ['2026-12-02', 'Home loan leads', '120001', 'Salaried 25-45', 'Ad A', 'Feed', '3,500', '60000', '1200', '25'],
    ]);

    expect($import)
        ->status->toBe(ImportStatus::Completed)
        ->total_rows->toBe(5)
        ->imported_rows->toBe(4)
        ->failed_rows->toBe(1)
        ->errors->toBe([['row' => 2, 'message' => 'No campaign ID or name (a totals row?).']])
        ->date_from->toDateString()->toBe('2026-12-01')
        ->date_until->toDateString()->toBe('2026-12-02');

    expect(AdSpendSnapshot::query()->orderBy('date')->orderBy('ad_key')->get()->map(fn (AdSpendSnapshot $snapshot): array => [$snapshot->date->toDateString(), $snapshot->campaign_key, $snapshot->adset_key, $snapshot->ad_key, $snapshot->ad_name, $snapshot->spend, $snapshot->impressions, $snapshot->clicks, $snapshot->reported_leads, $snapshot->source])->all())
        ->toBe([
            ['2026-12-01', '120001', 'name:salaried 25-45', 'name:ad a', 'Ad A', '1300.00', 21000, 420, 11, AdDataSource::Import],
            ['2026-12-01', '120001', 'name:salaried 25-45', 'name:ad b', 'Ad B', '700.00', 9000, 180, 4, AdDataSource::Import],
            ['2026-12-02', '120001', 'name:salaried 25-45', 'name:ad a', 'Ad A', '3500.00', 60000, 1200, 25, AdDataSource::Import],
        ]);
});

it('replaces a whole campaign day when the next file is more or less detailed', function () {
    importSpend([['Day', 'Campaign', 'Cost'], ['2026-12-01', 'Brand search', '1000'], ['2026-12-01', 'Generic search', '400']]);
    importSpend([['Day', 'Campaign', 'Ad group', 'Cost'], ['2026-12-01', 'Brand search', 'Exact', '700'], ['2026-12-01', 'Brand search', 'Phrase', '350']]);

    expect(AdSpendSnapshot::query()->orderBy('campaign_key')->orderBy('adset_key')->get()->map(fn (AdSpendSnapshot $snapshot): array => [$snapshot->campaign_key, $snapshot->adset_key, $snapshot->spend])->all())
        ->toBe([['name:brand search', 'name:exact', '700.00'], ['name:brand search', 'name:phrase', '350.00'], ['name:generic search', '', '400.00']]);

    importSpend([['Day', 'Campaign', 'Cost'], ['2026-12-01', 'Brand search', '1060']]);

    expect(AdSpendSnapshot::query()->where('campaign_key', 'name:brand search')->get()->map(fn (AdSpendSnapshot $snapshot): array => [$snapshot->adset_key, $snapshot->spend])->all())
        ->toBe([['', '1060.00']]);
});

it('replaces a day and campaign imported again instead of counting its spend twice', function () {
    importSpend([['Day', 'Campaign', 'Cost'], ['2026-12-01', 'Brand search', '1000']]);
    importSpend([['Day', 'Campaign', 'Cost'], ['2026-12-01', 'Brand search', '1250'], ['2026-12-02', 'Brand search', '300']]);

    expect(AdSpendSnapshot::query()->orderBy('date')->pluck('spend')->all())->toBe(['1250.00', '300.00'])
        ->and(AdSpendSnapshot::query()->first()->campaign_key)->toBe('name:brand search');
});

it('reads day-first or month-first dates as chosen', function (string $order, string $expected) {
    importSpend([['Day', 'Campaign', 'Cost'], ['03/04/2026', 'Brand search', '10']], ['date_order' => $order]);

    expect(AdSpendSnapshot::query()->sole()->date->toDateString())->toBe($expected);
})->with([
    'day first' => ['dmy', '2026-04-03'],
    'month first' => ['mdy', '2026-03-04'],
]);

it('refuses rows it cannot trust', function (array $row, string $problem) {
    $import = importSpend([['Day', 'Campaign', 'Currency code', 'Cost'], $row]);

    expect($import->failed_rows)->toBe(1)
        ->and($import->errors[0]['message'])->toContain($problem)
        ->and(AdSpendSnapshot::query()->count())->toBe(0);
})->with([
    'not a date' => [['soon', 'Brand', 'INR', '10'], 'is not a date'],
    'a future day' => [[now()->addDays(3)->toDateString(), 'Brand', 'INR', '10'], 'is not a day spend can be reported for'],
    'another currency' => [['2026-12-01', 'Brand', 'USD', '10'], 'Spend is in USD'],
    'not an amount' => [['2026-12-01', 'Brand', 'INR', 'n/a'], 'is not an amount spent'],
    'a negative amount' => [['2026-12-01', 'Brand', 'INR', '-5'], 'is not an amount spent'],
]);

it('reads amounts as spreadsheets write them', function (string $value, ?float $expected) {
    expect(AdSpendImportManager::parseNumber($value))->toBe($expected);
})->with([
    'rupees with thousands' => ['₹1,23,456.50', 123456.5],
    'dollars' => ['$ 99', 99.0],
    'decimal comma' => ['1.234,50', 1234.5],
    'thousands only' => ['1,234', 1234.0],
    'empty' => ['', 0.0],
    'text' => ['n/a', null],
]);

it('refuses a file already imported into the account, and an unmapped spend column', function () {
    $rows = [['Day', 'Campaign', 'Cost'], ['2026-12-01', 'Brand', '10']];
    importSpend($rows);

    expect(fn () => spendFile($rows))->toThrow(ValidationException::class, 'already imported');

    $import = spendFile([['Day', 'Campaign', 'Amount'], ['2026-12-01', 'Brand', '10']]);

    expect(fn () => $this->manager->start($import, (array) $import->column_map, $this->user))->toThrow(ValidationException::class, 'the day and the spend');
});

it('deletes the uploaded file once it is imported or cannot be', function () {
    importSpend([['Date', 'Campaign', 'Spend'], ['14/12/2026', 'Home loans', '100']]);

    expect(Storage::disk('local')->allFiles())->toBe([]);

    $import = spendFile([['Date', 'Campaign', 'Spend'], ['15/12/2026', 'Home loans', '100']], 'next.csv');
    $this->manager->fail($import, 'The import stopped.');

    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('asks for the file again when it is gone before the import runs', function () {
    $import = spendFile([['Date', 'Campaign', 'Spend'], ['14/12/2026', 'Home loans', '100']]);
    Storage::disk('local')->delete($import->file_path);
    $this->manager->start($import, $import->column_map, $this->user);

    expect($import->fresh())->status->toBe(ImportStatus::Failed)->error->toContain('Upload it again');
});
