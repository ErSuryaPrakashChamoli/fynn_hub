<?php

use App\Enums\AssetScanStatus;
use App\Enums\CreatorFileKind;
use App\Enums\ImportStatus;
use App\Enums\RenditionStatus;
use App\Enums\SourceDriver;
use App\Enums\UserRole;
use App\Filament\Resources\ReputationSources\Pages\ManageReputationSources;
use App\Models\AdAccount;
use App\Models\Expense;
use App\Models\Lead;
use App\Models\LeadSource;
use App\Models\ReputationSource;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ads\AdSpendImportManager;
use App\Services\Clients\ClientDocumentStore;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Media\LocalMediaFile;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Creators\CreatorFiles;
use App\Services\Finance\ExpenseLedger;
use App\Services\Imports\LeadImportManager;
use App\Services\Imports\OutcomeImportManager;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

uses(LazilyRefreshDatabase::class);

/*
 * These tests keep files in a real S3-compatible bucket, named by
 * FLI_TEST_S3_BUCKET, FLI_TEST_S3_KEY and FLI_TEST_S3_SECRET, with
 * FLI_TEST_S3_REGION and, for a service other than AWS,
 * FLI_TEST_S3_ENDPOINT. Give the key only the four rights
 * docs/DEPLOYMENT.md names. Every test works in a new folder of the bucket
 * and deletes what it stored there. Without a bucket they are skipped, and
 * ObjectStorageTest still covers the behaviour with a simulated one.
 */
beforeEach(function () {
    $bucket = getenv('FLI_TEST_S3_BUCKET') ?: null;
    $key = getenv('FLI_TEST_S3_KEY') ?: null;
    $secret = getenv('FLI_TEST_S3_SECRET') ?: null;

    if ($bucket === null || $key === null || $secret === null) {
        $this->markTestSkipped('Needs a bucket: set FLI_TEST_S3_BUCKET, FLI_TEST_S3_KEY and FLI_TEST_S3_SECRET.');
    }

    config([
        'filesystems.disks.s3' => [
            ...config('filesystems.disks.s3'),
            'key' => $key,
            'secret' => $secret,
            'bucket' => $bucket,
            'region' => getenv('FLI_TEST_S3_REGION') ?: 'us-east-1',
            'endpoint' => getenv('FLI_TEST_S3_ENDPOINT') ?: null,
            'use_path_style_endpoint' => (bool) getenv('FLI_TEST_S3_ENDPOINT'),
            'root' => 'fli-test-'.Str::lower((string) Str::ulid()),
        ],
        'fynnhub.clients.documents_disk' => 's3',
        'fynnhub.finance.receipts_disk' => 's3',
        'fynnhub.assets.disk' => 's3',
        'fynnhub.creators.files_disk' => 's3',
        'fynnhub.imports.disk' => 's3',
    ]);
    Storage::forgetDisk('s3');
    $this->bucket = Storage::disk('s3');
    $this->user = User::factory()->role(UserRole::Admin)->create();
    scansAs(ScanResult::clean());
});

afterEach(function () {
    if (isset($this->bucket)) {
        $this->bucket->delete($this->bucket->allFiles());
    }
});

function bodyOf(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

it('keeps and returns the files of client documents and expenses, and deletes them', function () {
    $this->bucket->put('client-documents/1/proposal.pdf', '%PDF-1.4 proposal', 'private');
    $this->bucket->put('expense-receipts/1/shoot.pdf', '%PDF-1.4 receipt', 'private');
    $documents = app(ClientDocumentStore::class);

    $document = $documents->record(['workspace_id' => Workspace::factory()->create()->id, 'type' => 'proposal', 'title' => 'Q1 proposal', 'status' => 'sent'], 'client-documents/1/proposal.pdf', 'proposal.pdf', $this->user)->refresh();
    $expense = Expense::factory()->create(['receipt_path' => 'expense-receipts/1/shoot.pdf', 'receipt_name' => 'shoot.pdf'])->refresh();

    expect($document)->disk->toBe('s3')->size->toBe(17)->mime_type->toBe('application/pdf')->sha256->toBe(hash('sha256', '%PDF-1.4 proposal'))
        ->and(bodyOf($documents->download($document, $this->user)))->toBe('%PDF-1.4 proposal')
        ->and(bodyOf(app(ExpenseLedger::class)->downloadReceipt($expense, $this->user)))->toBe('%PDF-1.4 receipt');

    $documents->delete($document);
    $expense->delete();

    expect($this->bucket->allFiles())->toBe([]);
});

it('shows a library image only through its signed link', function () {
    $image = UploadedFile::fake()->image('banner.png', 64, 32);
    $this->bucket->putFileAs('assets/1', $image, 'banner.png', 'private');
    $library = app(AssetLibrary::class);

    $asset = $library->create(['workspace_id' => Workspace::factory()->create()->id, 'title' => 'Banner', 'rights' => 'owned'], 'assets/1/banner.png', 'banner.png', $this->user);
    $link = (string) $library->previewUrl($asset);

    expect($asset->currentVersion)->width->toBe(64)->height->toBe(32)
        ->and(Http::get($link)->body() === $image->getContent())->toBeTrue()
        ->and(Http::get(Str::before($link, '?'))->status())->toBe(403)
        ->and(Http::get(str_replace('banner.png', 'other.png', $link))->status())->toBe(403);
});

it('uploads a large file in parts and gives it back unchanged', function () {
    $contents = random_bytes(17 * 1024 * 1024);

    $this->bucket->put('assets/1/film.mp4', $contents, 'private');

    expect($this->bucket->size('assets/1/film.mp4'))->toBe(strlen($contents))
        ->and(LocalMediaFile::use('s3', 'assets/1/film.mp4', fn (string $file): string => (string) hash_file('sha256', $file)))->toBe(hash('sha256', $contents));
});

it('imports customers from a spreadsheet and deletes it', function (string $format) {
    $file = (string) tempnam(sys_get_temp_dir(), 'test-sheet-');

    if ($format === 'xlsx') {
        $writer = new Writer;
        $writer->openToFile($file);
        $writer->addRows([Row::fromValues(['Name', 'Mobile']), Row::fromValues(['Asha', '9876543210'])]);
        $writer->close();
    } else {
        file_put_contents($file, "Name,Mobile\nAsha,9876543210\n");
    }

    $this->bucket->put("lead-imports/1/leads.{$format}", (string) file_get_contents($file), 'private');
    unlink($file);
    $manager = app(LeadImportManager::class);

    $import = $manager->prepare("lead-imports/1/leads.{$format}", "leads.{$format}", LeadSource::factory()->create(['driver' => SourceDriver::CsvImport]), null, $this->user);
    $manager->start($import, $import->column_map, true, 'Customers agreed on the paper form.', $this->user);

    expect($import->fresh())->status->toBe(ImportStatus::Completed)->created_rows->toBe(1)
        ->and($this->bucket->allFiles())->toBe([]);
})->with(['csv', 'xlsx']);

it('imports ad spend and a file uploaded on a page, and deletes both', function () {
    $this->actingAs($this->user);
    $this->bucket->put('ad-spend-imports/1/spend.csv', "Date,Campaign,Spend\n".now()->subDay()->format('d/m/Y').",Home loans,1500\n", 'private');
    $manager = app(AdSpendImportManager::class);

    $import = $manager->prepare('ad-spend-imports/1/spend.csv', 'spend.csv', AdAccount::factory()->create(['currency' => 'INR']), $this->user);
    $manager->start($import, $import->column_map, $this->user);

    expect($import->fresh())->status->toBe(ImportStatus::Completed)->imported_rows->toBe(1);

    Livewire::test(ManageReputationSources::class)->callAction(
        TestAction::make('import')->table(ReputationSource::factory()->create()),
        data: ['file' => UploadedFile::fake()->createWithContent('reviews.csv', "Reviewer,Rating,Review,Date\nAsha,5,Quick and easy,2026-12-10\n")],
    )->assertHasNoActionErrors()->assertNotified('1 imported');

    expect($this->bucket->allFiles())->toBe([]);
});

it('keeps creator files and imports sales outcomes, and deletes both', function () {
    $path = CreatorFiles::directory(CreatorFileKind::Draft).'/reel.mp4';
    $this->bucket->put($path, 'a draft reel', 'private');
    $files = app(CreatorFiles::class);

    $file = $files->record(CreatorFileKind::Draft, ['workspace_id' => Workspace::factory()->create()->id], $path, 'reel.mp4', null, $this->user, 1)->refresh();

    expect($file)->disk->toBe('s3')->size->toBe(12)->sha256->toBe(hash('sha256', 'a draft reel'))
        ->and(bodyOf($files->download($file, $this->user)))->toBe('a draft reel');

    $files->delete($file, $this->user);
    $lead = Lead::factory()->create(['received_at' => now()->subDays(5)]);
    $this->bucket->put('outcome-imports/1/sales.csv', "Lead reference,Stage\n{$lead->reference},Qualified\n", 'private');
    $manager = app(OutcomeImportManager::class);

    $import = $manager->prepare('outcome-imports/1/sales.csv', 'sales.csv', $this->user);
    $manager->start($import, $import->column_map, $this->user);

    expect($import->fresh())->status->toBe(ImportStatus::Completed)->recorded_rows->toBe(1)
        ->and($this->bucket->allFiles())->toBe([]);
});

it('makes every file from a video kept in the bucket', function () {
    $ffmpeg = getenv('FLI_TEST_FFMPEG_PATH') ?: null;
    $ffprobe = getenv('FLI_TEST_FFPROBE_PATH') ?: null;

    if ($ffmpeg === null || $ffprobe === null) {
        $this->markTestSkipped('Needs FFmpeg: set FLI_TEST_FFMPEG_PATH and FLI_TEST_FFPROBE_PATH.');
    }

    config(['fynnhub.assets.ffmpeg' => $ffmpeg, 'fynnhub.social.ffprobe' => $ffprobe]);
    $file = sys_get_temp_dir().'/test-video-'.Str::random(12).'.mp4';
    Process::run([$ffmpeg, '-nostdin', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc=size=1280x720:rate=25', '-t', '2', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', $file])->throw();
    $this->bucket->put('assets/1/pattern.mp4', (string) file_get_contents($file), 'private');
    unlink($file);
    $library = app(AssetLibrary::class);

    $asset = $library->create(['workspace_id' => Workspace::factory()->create()->id, 'title' => 'Pattern', 'rights' => 'owned'], 'assets/1/pattern.mp4', 'pattern.mp4', $this->user);
    $version = $asset->versions()->sole();
    $renditions = $version->renditions()->get();

    expect($version)->scan_status->toBe(AssetScanStatus::Clean)->width->toBe(1280)->height->toBe(720)
        ->and($renditions)->toHaveCount(5)
        ->and($renditions->pluck('status')->unique()->all())->toBe([RenditionStatus::Ready])
        ->and($this->bucket->allFiles())->toHaveCount(6)
        ->and(Http::get((string) $library->videoPreviewUrl($asset))->successful())->toBeTrue();
});
