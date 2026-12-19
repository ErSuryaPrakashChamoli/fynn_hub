<?php

use App\Enums\AlertSeverity;
use App\Enums\AssetScanStatus;
use App\Enums\ImportStatus;
use App\Enums\SourceDriver;
use App\Enums\UserRole;
use App\Filament\Resources\EmailSuppressions\Pages\ListEmailSuppressions;
use App\Filament\Resources\LeadImports\Pages\ViewLeadImport;
use App\Filament\Resources\ReputationSources\Pages\ManageReputationSources;
use App\Filament\Resources\SeoProjects\Pages\ViewSeoProject;
use App\Models\AdAccount;
use App\Models\Alert;
use App\Models\AssetVersion;
use App\Models\Expense;
use App\Models\Lead;
use App\Models\LeadImport;
use App\Models\LeadSource;
use App\Models\Organization;
use App\Models\OutcomeImport;
use App\Models\ReputationSource;
use App\Models\SeoProject;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ads\AdSpendImportManager;
use App\Services\Clients\ClientDocumentStore;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Media\LocalMediaFile;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Finance\ExpenseLedger;
use App\Services\Imports\LeadImportManager;
use App\Services\Imports\OutcomeImportManager;
use App\Support\Tenancy\TenantContext;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Filament\Actions\Testing\TestAction;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToWriteFile;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

uses(LazilyRefreshDatabase::class);

/**
 * Point the s3 disk at an in-memory bucket: the AWS SDK builds and signs
 * every request as for a real S3-compatible service, and this handler
 * answers it instead of the network. The key has the four rights
 * docs/DEPLOYMENT.md names, so a request that sets an access control list is
 * answered with Access Denied, and so are the commands named in the
 * test.bucket_refuses setting; test.bucket_misbehaves makes the bucket keep
 * what it should delete or give back something else.
 *
 * @return ArrayObject<string, array{body: string, type: ?string, parts?: int}>
 */
function inMemoryBucket(): ArrayObject
{
    $objects = new ArrayObject;
    $parts = new ArrayObject;

    $handler = function (CommandInterface $command) use ($objects, $parts): PromiseInterface {
        $key = (string) ($command['Key'] ?? '');
        $denied = isset($command['ACL']) || in_array($command->getName(), (array) config('test.bucket_refuses'), true);

        if ($denied) {
            return Create::rejectionFor(new S3Exception('Access Denied', $command, ['code' => 'AccessDenied', 'response' => new Response(403)]));
        }

        $missing = fn (): PromiseInterface => Create::rejectionFor(new S3Exception('Not Found', $command, ['code' => 'NotFound', 'response' => new Response(404)]));

        return match ($command->getName()) {
            'PutObject' => Create::promiseFor(new Result(tap([], function () use ($objects, $key, $command): void {
                $objects[$key] = ['body' => (string) $command['Body'], 'type' => $command['ContentType'] ?? null];
            }))),
            'CreateMultipartUpload' => Create::promiseFor(new Result(['UploadId' => 'upload-1'])),
            'UploadPart' => Create::promiseFor(new Result(tap(['ETag' => '"part"'], function () use ($parts, $command): void {
                $parts[$command['PartNumber']] = (string) $command['Body'];
            }))),
            'CompleteMultipartUpload' => Create::promiseFor(new Result(tap([], function () use ($objects, $parts, $key): void {
                $parts->ksort();
                $objects[$key] = ['body' => implode('', $parts->getArrayCopy()), 'type' => null, 'parts' => count($parts)];
            }))),
            'HeadObject' => isset($objects[$key])
                ? Create::promiseFor(new Result(['ContentLength' => strlen($objects[$key]['body']), 'ContentType' => $objects[$key]['type'], 'LastModified' => now()]))
                : $missing(),
            'GetObject' => isset($objects[$key])
                ? Create::promiseFor(new Result(['Body' => Utils::streamFor(config('test.bucket_misbehaves') === 'alters' ? 'something else' : $objects[$key]['body']), 'ContentLength' => strlen($objects[$key]['body']), 'ContentType' => $objects[$key]['type']]))
                : $missing(),
            'DeleteObject' => Create::promiseFor(new Result(tap([], function () use ($objects, $key): void {
                if (config('test.bucket_misbehaves') !== 'keeps') {
                    unset($objects[$key]);
                }
            }))),
            'ListObjectsV2' => Create::promiseFor(new Result(['KeyCount' => count(array_filter(array_keys($objects->getArrayCopy()), fn (string $name): bool => str_starts_with($name, (string) $command['Prefix'])))])),
            default => throw new LogicException('Unexpected S3 call '.$command->getName()),
        };
    };

    useBucket(['handler' => $handler]);

    return $objects;
}

/**
 * The s3 disk as config/filesystems.php sets it up, with a bucket and keys.
 *
 * @param  array<string, mixed>  $settings
 */
function useBucket(array $settings): void
{
    config(['filesystems.disks.s3' => [
        ...config('filesystems.disks.s3'),
        'key' => 'test-key',
        'secret' => 'test-secret',
        'region' => 'ap-south-1',
        'bucket' => 'fynnhub-test',
        'endpoint' => 'https://storage.example.test',
        'use_path_style_endpoint' => true,
        ...$settings,
    ]]);
    Storage::forgetDisk('s3');
}

/**
 * Temporary copies of a stored file, found by a text it holds.
 *
 * @return list<string>
 */
function copiesHolding(string $text): array
{
    return array_values(array_filter(
        glob(sys_get_temp_dir().'/fli-media-*') ?: [],
        fn (string $file): bool => str_contains((string) @file_get_contents($file), $text),
    ));
}

/**
 * Answer links to the bucket as a service does: a signed link gives the
 * file, and an unsigned one only when the bucket is public.
 *
 * @param  ArrayObject<string, array{body: string, type: ?string}>  $objects
 */
function serveBucketLinks(ArrayObject $objects, bool $isPublic = false, bool $signedLinksWork = true): void
{
    Http::fake(['storage.example.test/*' => function (Request $request) use ($objects, $isPublic, $signedLinksWork) {
        $key = Str::after((string) parse_url($request->url(), PHP_URL_PATH), '/fynnhub-test/');
        $isSigned = str_contains($request->url(), 'X-Amz-Signature=');

        return ($isSigned ? $signedLinksWork : $isPublic) && isset($objects[$key])
            ? Http::response($objects[$key]['body'])
            : Http::response('<Error><Code>AccessDenied</Code></Error>', 403);
    }]);
}

/**
 * @return array{int, string} exit code and output, on one line
 */
function checkStorage(): array
{
    return [Artisan::call('fynnhub:storage-check'), (string) preg_replace('/\s+/', ' ', Artisan::output())];
}

function streamedContent(StreamedResponse $response): string
{
    ob_start();
    $response->sendContent();

    return (string) ob_get_clean();
}

beforeEach(function () {
    $this->bucket = inMemoryBucket();
    $this->user = User::factory()->role(UserRole::Admin)->create();
    scansAs(ScanResult::clean());
});

it('keeps client documents on S3-compatible object storage', function () {
    config(['fynnhub.clients.documents_disk' => 's3']);
    Storage::disk('s3')->put('client-documents/1/proposal.pdf', '%PDF-1.4 proposal');
    $store = app(ClientDocumentStore::class);

    $document = $store->record(['workspace_id' => Workspace::factory()->create()->id, 'type' => 'proposal', 'title' => 'Q1 proposal', 'status' => 'sent'], 'client-documents/1/proposal.pdf', 'proposal.pdf', $this->user)->refresh();

    expect($document)
        ->disk->toBe('s3')
        ->size->toBe(17)
        ->mime_type->toBe('application/pdf')
        ->sha256->toBe(hash('sha256', '%PDF-1.4 proposal'))
        ->and(streamedContent($store->download($document, $this->user)))->toBe('%PDF-1.4 proposal');

    $store->delete($document);

    expect($this->bucket)->toHaveCount(0);
});

it('keeps expense receipts on S3-compatible object storage', function () {
    config(['fynnhub.finance.receipts_disk' => 's3']);
    Storage::disk('s3')->put('expense-receipts/1/shoot.pdf', '%PDF-1.4 receipt');

    $expense = Expense::factory()->create(['receipt_path' => 'expense-receipts/1/shoot.pdf', 'receipt_name' => 'shoot.pdf'])->refresh();

    expect($expense->receipt_disk)->toBe('s3')
        ->and(streamedContent(app(ExpenseLedger::class)->downloadReceipt($expense, $this->user)))->toBe('%PDF-1.4 receipt');

    $expense->delete();

    expect($this->bucket)->toHaveCount(0);
});

it('imports customers from a spreadsheet in the bucket and leaves no copy behind', function (string $format) {
    config(['fynnhub.imports.disk' => 's3']);
    $this->actingAs($this->user);
    $name = 'Asha '.Str::random(12);

    if ($format === 'xlsx') {
        $file = (string) tempnam(sys_get_temp_dir(), 'test-xlsx-');
        $writer = new Writer;
        $writer->openToFile($file);
        $writer->addRows([Row::fromValues(['Name', 'Mobile']), Row::fromValues([$name, '9876543210'])]);
        $writer->close();
        $content = (string) file_get_contents($file);
        unlink($file);
    } else {
        $content = "Name,Mobile\n{$name},9876543210\n";
    }

    Storage::disk('s3')->put("lead-imports/1/leads.{$format}", $content);
    $manager = app(LeadImportManager::class);
    $source = LeadSource::factory()->create(['driver' => SourceDriver::CsvImport]);
    $import = $manager->prepare("lead-imports/1/leads.{$format}", "leads.{$format}", $source, null, $this->user);

    expect($import->file_hash)->toBe(hash('sha256', $content))->and($import->headers)->toBe(['Name', 'Mobile']);

    Livewire::test(ViewLeadImport::class, ['record' => $import->getKey()])
        ->mountAction('start')
        ->assertMountedActionModalSee('Mobile (e.g. 98******10)');

    $manager->start($import, $import->column_map, true, 'Customers agreed on the paper form.', $this->user);

    expect($import->fresh())->status->toBe(ImportStatus::Completed)->created_rows->toBe(1)->file_path->toBeNull()
        ->and($this->bucket)->toHaveCount(0)
        ->and($format === 'csv' ? copiesHolding($name) : [])->toBe([]);
})->with(['csv', 'xlsx']);

it('imports sales outcomes and ad spend from the bucket', function () {
    config(['fynnhub.imports.disk' => 's3']);
    $lead = Lead::factory()->create(['received_at' => now()->subDays(5)]);
    Storage::disk('s3')->put('outcome-imports/1/sales.csv', "Lead reference,Stage\n{$lead->reference},Qualified\n");
    Storage::disk('s3')->put('ad-spend-imports/1/spend.csv', "Date,Campaign,Spend\n".now()->subDay()->format('d/m/Y').",Home loans,1500\n");

    $outcomes = app(OutcomeImportManager::class)->prepare('outcome-imports/1/sales.csv', 'sales.csv', $this->user);
    app(OutcomeImportManager::class)->start($outcomes, $outcomes->column_map, $this->user);
    $spend = app(AdSpendImportManager::class)->prepare('ad-spend-imports/1/spend.csv', 'spend.csv', AdAccount::factory()->create(['currency' => 'INR']), $this->user);
    app(AdSpendImportManager::class)->start($spend, $spend->column_map, $this->user);

    expect($outcomes->fresh())->status->toBe(ImportStatus::Completed)->recorded_rows->toBe(1)
        ->and($spend->fresh())->status->toBe(ImportStatus::Completed)->imported_rows->toBe(1)
        ->and($this->bucket)->toHaveCount(0)
        ->and(copiesHolding($lead->reference))->toBe([]);
});

it('reads the files members upload on other pages from the bucket, then deletes them', function (Closure $upload, string $notice) {
    config(['fynnhub.imports.disk' => 's3']);
    $this->actingAs($this->user);

    $upload()->assertHasNoActionErrors()->assertNotified($notice);

    expect($this->bucket)->toHaveCount(0);
})->with([
    'reviews' => [fn () => Livewire::test(ManageReputationSources::class)->callAction(
        TestAction::make('import')->table(ReputationSource::factory()->create()),
        data: ['file' => UploadedFile::fake()->createWithContent('reviews.csv', "Reviewer,Rating,Review,Date\nAsha,5,Quick and easy,2026-12-10\n")],
    ), '1 imported'],
    'bounces' => [fn () => Livewire::test(ListEmailSuppressions::class)->callAction(
        'import',
        data: ['file' => UploadedFile::fake()->createWithContent('bounces.csv', "Email,Type,Date\npriya@example.com,bounce,2026-12-10\n")],
    ), '1 reports read, 1 addresses suppressed'],
    'rankings' => [fn () => Livewire::test(ViewSeoProject::class, ['record' => SeoProject::factory()->create()->getRouteKey()])->callAction(
        'importRankings',
        data: ['file' => UploadedFile::fake()->createWithContent('rankings.csv', "Keyword,Position,Date\nhome loan,4,2026-12-10\n")],
    ), '1 positions imported'],
]);

it('leaves who can read a file to the bucket, also for files it uploads in parts', function (string $contents, int $numberOfParts) {
    Storage::disk('s3')->put('file.bin', $contents, 'private');

    expect($this->bucket['file.bin']['body'] === $contents)->toBeTrue()
        ->and($this->bucket['file.bin']['parts'] ?? 1)->toBe($numberOfParts);
})->with([
    'a small file' => ['text', 1],
    'a file over 16 MB' => [fn (): string => random_bytes(17 * 1024 * 1024), 4],
]);

it('never takes a write or delete the bucket refused for done', function () {
    Storage::disk('s3')->put('kept.txt', 'kept');
    config(['test.bucket_refuses' => ['PutObject', 'DeleteObject']]);

    expect(fn () => Storage::disk('s3')->put('new.txt', 'new'))->toThrow(UnableToWriteFile::class)
        ->and(fn () => Storage::disk('s3')->delete('kept.txt'))->toThrow(UnableToDeleteFile::class);
});

it('keeps track of a customer spreadsheet the bucket would not delete, and deletes it later', function () {
    Exceptions::fake();
    config(['fynnhub.imports.disk' => 's3', 'fynnhub.retention.import_file_days' => 30]);
    Storage::disk('s3')->put('lead-imports/1/leads.csv', "Name,Mobile\nAsha,9876543210\n");
    $manager = app(LeadImportManager::class);
    $import = $manager->prepare('lead-imports/1/leads.csv', 'leads.csv', LeadSource::factory()->create(['driver' => SourceDriver::CsvImport]), null, $this->user);
    config(['test.bucket_refuses' => ['DeleteObject']]);
    $manager->start($import, $import->column_map, false, null, $this->user);

    expect($import->refresh())->status->toBe(ImportStatus::Completed)->file_path->toBe('lead-imports/1/leads.csv')
        ->and(fn () => $manager->discard($import))->toThrow(ValidationException::class, 'could not be deleted from storage')
        ->and($import->fresh())->not->toBeNull();
    Exceptions::assertReported(UnableToDeleteFile::class);

    $this->travel(31)->days();
    $this->artisan('fynnhub:prune')->expectsOutputToContain('Deleted 0 spreadsheet(s)');
    config(['test.bucket_refuses' => []]);
    $this->artisan('fynnhub:prune')->expectsOutputToContain('Deleted 1 spreadsheet(s)');

    expect($import->fresh()->file_path)->toBeNull()->and($this->bucket)->toHaveCount(0);
});

it('deletes spreadsheets nobody imported after their period, in every organization, but none that is waiting or recent', function () {
    config(['fynnhub.imports.disk' => 's3', 'fynnhub.retention.import_file_days' => 30]);
    $this->travelTo('2026-11-19 02:29:59');
    $old = LeadImport::factory()->create(['status' => ImportStatus::AwaitingMapping, 'file_path' => 'old.csv']);
    $queued = LeadImport::factory()->create(['status' => ImportStatus::Queued, 'file_path' => 'queued.csv']);
    $running = OutcomeImport::factory()->create(['status' => ImportStatus::Processing, 'file_path' => 'running.csv']);
    $elsewhere = TenantContext::run(Organization::factory()->create(), fn (): OutcomeImport => OutcomeImport::factory()->create(['status' => ImportStatus::AwaitingMapping, 'file_path' => 'elsewhere.csv']));
    $this->travelTo('2026-11-19 02:30:00');
    $recent = LeadImport::factory()->create(['status' => ImportStatus::AwaitingMapping, 'file_path' => 'recent.csv']);

    foreach (['old', 'queued', 'running', 'elsewhere', 'recent'] as $name) {
        Storage::disk('s3')->put("{$name}.csv", 'Name,Mobile');
    }

    $this->travelTo('2026-12-19 02:30:00');
    $this->artisan('fynnhub:prune')->expectsOutputToContain('Deleted 2 spreadsheet(s) left from imports.')->assertSuccessful();

    expect(array_keys($this->bucket->getArrayCopy()))->toBe(['queued.csv', 'running.csv', 'recent.csv'])
        ->and($old->fresh()->file_path)->toBeNull()
        ->and(OutcomeImport::query()->withoutGlobalScopes()->find($elsewhere->id)->file_path)->toBeNull()
        ->and([$queued->fresh()->file_path, $running->fresh()->file_path, $recent->fresh()->file_path])->toBe(['queued.csv', 'running.csv', 'recent.csv']);
});

it('says so when an infected file could not be deleted', function (Closure $scan) {
    Exceptions::fake();
    config(['fynnhub.clients.documents_disk' => 's3', 'test.bucket_refuses' => ['DeleteObject']]);
    $path = $scan($this->user);

    $alert = Alert::query()->where('severity', AlertSeverity::Critical)->sole();

    expect($alert->message)->toContain('Eicar-Test-Signature')->toContain('could not be deleted from storage')->toContain('"s3" disk: '.$path)->not->toContain('was deleted')
        ->and($this->bucket)->toHaveCount(1);
    Exceptions::assertReported(UnableToDeleteFile::class);
})->with([
    'client document' => [function (User $user): string {
        scansAs(ScanResult::infected('Eicar-Test-Signature'));
        Storage::disk('s3')->put('client-documents/1/bad.pdf', 'bad');
        app(ClientDocumentStore::class)->record(['workspace_id' => Workspace::factory()->create()->id, 'type' => 'proposal', 'title' => 'Bad', 'status' => 'sent'], 'client-documents/1/bad.pdf', 'bad.pdf', $user);

        return 'client-documents/1/bad.pdf';
    }],
    'asset' => [function (): string {
        $version = AssetVersion::factory()->create(['disk' => 's3', 'scan_status' => AssetScanStatus::Pending]);
        Storage::disk('s3')->put($version->path, 'bad');
        app(AssetLibrary::class)->applyScan($version, ScanResult::infected('Eicar-Test-Signature'));

        return $version->path;
    }],
]);

it('sends the checksums AWS accepts unless a service needs them left out', function (?string $setting, bool $isSent) {
    $requests = [];
    useBucket([
        ...($setting === null ? [] : ['request_checksum_calculation' => $setting]),
        'http_handler' => function (RequestInterface $request) use (&$requests): PromiseInterface {
            $requests[] = $request;

            return Create::promiseFor(new Response(200));
        },
    ]);

    Storage::disk('s3')->put('file.txt', 'text');

    expect($requests)->toHaveCount(1)
        ->and($requests[0]->hasHeader('x-amz-checksum-crc32'))->toBe($isSent);
})->with([[null, true], ['when_required', false]]);

it('checks each disk once, in the way the panel uses it, and leaves nothing behind', function () {
    Storage::fake('local');
    config(['fynnhub.assets.disk' => 's3', 'fynnhub.imports.disk' => 's3']);
    serveBucketLinks($this->bucket);

    [$code, $output] = checkStorage();

    expect($code)->toBe(0)
        ->and($output)->toContain('Disk "local" (client documents, expense receipts, creator files): works. Files stay on this server.')
        ->and($output)->toContain('Disk "s3" (the asset library, spreadsheets to import): works. Files open only through a short-lived link.')
        ->and($this->bucket)->toHaveCount(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
    Http::assertSentCount(2);
});

it('fails the storage check when the disk does not do what the panel needs', function (Closure $break, string $problem) {
    Storage::fake('local');
    config(['fynnhub.assets.disk' => 's3']);
    serveBucketLinks($this->bucket);
    $break($this->bucket);

    [$code, $output] = checkStorage();

    expect($code)->toBe(1)->and($output)->toContain('Disk "s3" (the asset library): ')->toContain($problem)->toContain('Disk "local"')->not->toContain('X-Amz-');
})->with([
    'a public bucket' => [fn (ArrayObject $bucket) => Http::swap(new Factory) ?? serveBucketLinks($bucket, isPublic: true), 'anyone can open the file without a signed link'],
    'signed links refused' => [fn (ArrayObject $bucket) => Http::swap(new Factory) ?? serveBucketLinks($bucket, signedLinksWork: false), 'could not be opened through a short-lived link (HTTP 403)'],
    'signed links that open something else' => [fn () => Http::swap(new Factory) ?? Http::fake(fn () => Http::response('<h1>Welcome</h1>')), 'could not be opened through a short-lived link (HTTP 200)'],
    'a file that comes back different' => [fn () => config(['test.bucket_misbehaves' => 'alters']), 'the stored file came back different'],
    'a file that stays after it is deleted' => [fn () => config(['test.bucket_misbehaves' => 'keeps']), 'still there after it was deleted'],
    'no right to write' => [fn () => config(['test.bucket_refuses' => ['PutObject']]), 'Unable to write file'],
    'no right to read' => [fn () => config(['test.bucket_refuses' => ['GetObject']]), 'Unable to read file'],
    'no right to list' => [fn () => config(['test.bucket_refuses' => ['ListObjectsV2']]), 'Unable to check existence'],
    'no right to delete' => [fn () => config(['test.bucket_refuses' => ['DeleteObject']]), 'Unable to delete file'],
    'a bucket nobody reaches' => [fn () => Http::swap(new Factory) ?? Http::fake(fn (Request $request) => throw new ConnectionException("cURL error 6: Could not resolve host for {$request->url()}")), 'Could not resolve host'],
]);

it('fails the storage check when this server cannot keep files', function () {
    Storage::fake('local');
    Storage::disk('local')->makeDirectory('storage-check');
    chmod(Storage::disk('local')->path('storage-check'), 0555);

    [$code, $output] = checkStorage();
    chmod(Storage::disk('local')->path('storage-check'), 0755);

    expect($code)->toBe(1)->and($output)->toContain('a file could not be stored.');
});

it('stops when a stored file cannot be read, also on a disk that does not raise its errors', function () {
    useBucket(['throw' => false]);
    Storage::disk('s3')->put('file.csv', 'Name');
    config(['test.bucket_refuses' => ['GetObject']]);

    expect(fn () => LocalMediaFile::use('s3', 'file.csv', fn (string $file): string => $file))->toThrow(RuntimeException::class, 'could not be read');
});

it('asks for the file again when an import is started after its file was deleted', function () {
    $this->actingAs($this->user);
    $import = LeadImport::factory()->create(['status' => ImportStatus::AwaitingMapping, 'file_path' => null]);

    Livewire::test(ViewLeadImport::class, ['record' => $import->getKey()])
        ->callAction('start', ['column_map' => $import->column_map])
        ->assertHasNoActionErrors();

    expect($import->fresh())->status->toBe(ImportStatus::Failed)->error->toContain('Upload it again');
});

it('refuses a file that is not a spreadsheet, says why, and deletes it', function () {
    config(['fynnhub.imports.disk' => 's3']);
    Storage::disk('s3')->put('lead-imports/1/leads.xlsx', 'not a workbook');

    expect(fn () => app(LeadImportManager::class)->prepare('lead-imports/1/leads.xlsx', 'leads.xlsx', LeadSource::factory()->create(['driver' => SourceDriver::CsvImport]), null, $this->user))
        ->toThrow(ValidationException::class, 'The file could not be read: ')
        ->and($this->bucket)->toHaveCount(0)
        ->and(LeadImport::query()->count())->toBe(0);
});

it('keeps track of a sales outcome file the bucket would not delete', function () {
    Exceptions::fake();
    config(['fynnhub.imports.disk' => 's3']);
    $lead = Lead::factory()->create(['received_at' => now()->subDays(5)]);
    Storage::disk('s3')->put('outcome-imports/1/sales.csv', "Lead reference,Stage\n{$lead->reference},Qualified\n");
    $manager = app(OutcomeImportManager::class);
    $import = $manager->prepare('outcome-imports/1/sales.csv', 'sales.csv', $this->user);
    config(['test.bucket_refuses' => ['DeleteObject']]);
    $manager->start($import, $import->column_map, $this->user);

    expect($import->refresh())->status->toBe(ImportStatus::Completed)->file_path->toBe('outcome-imports/1/sales.csv')
        ->and(fn () => $manager->discard($import, $this->user))->toThrow(ValidationException::class, 'could not be deleted from storage')
        ->and($import->fresh())->not->toBeNull();

    config(['test.bucket_refuses' => []]);
    $manager->discard($import, $this->user);

    expect($import->fresh())->toBeNull()->and($this->bucket)->toHaveCount(0);
});
