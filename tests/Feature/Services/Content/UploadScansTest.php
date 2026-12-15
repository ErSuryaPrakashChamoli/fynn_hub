<?php

use App\Enums\AlertSeverity;
use App\Enums\AssetScanStatus;
use App\Enums\UserRole;
use App\Jobs\ScanUpload;
use App\Models\Alert;
use App\Models\AuditLog;
use App\Models\ClientDocument;
use App\Models\Expense;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientDocumentStore;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Content\Scanning\UploadScans;
use App\Services\Finance\ExpenseLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(LazilyRefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    $this->user = User::factory()->role(UserRole::Admin)->create();
    $this->workspace = Workspace::factory()->create();
});

/**
 * Record a client document the way the panel's upload does.
 */
function uploadClientDocument(string $content = '%PDF-1.4 proposal'): ClientDocument
{
    $path = 'client-documents/'.test()->organization->id.'/proposal.pdf';
    Storage::disk('local')->put($path, $content);

    return app(ClientDocumentStore::class)->record(
        ['workspace_id' => test()->workspace->id, 'type' => 'proposal', 'title' => 'Q1 proposal', 'status' => 'sent'],
        $path,
        'proposal.pdf',
        test()->user,
    )->refresh();
}

/**
 * Record an expense with a receipt the way the panel's form does.
 */
function expenseWithReceipt(string $path = 'expense-receipts/1/shoot.pdf'): Expense
{
    Storage::disk('local')->put($path, '%PDF-1.4 receipt');

    return Expense::factory()->create(['description' => 'Product shoot', 'receipt_path' => $path, 'receipt_name' => 'Studio Nine.pdf'])->refresh();
}

/**
 * Download the file of a document or a receipt as the test user.
 */
function downloadUpload(ClientDocument|Expense $upload): mixed
{
    return $upload instanceof ClientDocument
        ? app(ClientDocumentStore::class)->download($upload, test()->user)
        : app(ExpenseLedger::class)->downloadReceipt($upload, test()->user);
}

dataset('uploads', [
    'client document' => [fn () => uploadClientDocument()],
    'expense receipt' => [fn () => expenseWithReceipt()],
]);

it('holds a new file back while it is scanned and serves it once clean', function (Closure $upload) {
    Queue::fake();
    $pending = $upload();
    $scannedAt = fn (ClientDocument|Expense $record) => $record instanceof ClientDocument ? $record->scanned_at : $record->receipt_scanned_at;

    expect($pending->scanStatus())->toBe(AssetScanStatus::Pending)
        ->and($scannedAt($pending))->toBeNull()
        ->and(fn () => downloadUpload($pending))->toThrow(ValidationException::class, 'still being checked for malware');
    Queue::assertPushedOn('assets', ScanUpload::class, fn (ScanUpload $job): bool => $job->model === $pending::class
        && $job->id === $pending->id
        && $job->path === $pending->scannedFile()['path']);

    scansAs(ScanResult::clean());
    app()->call([new ScanUpload($pending::class, $pending->id, $pending->scannedFile()['path']), 'handle']);
    $clean = $pending->fresh();

    expect($clean->scanStatus())->toBe(AssetScanStatus::Clean)
        ->and($scannedAt($clean))->not->toBeNull()
        ->and(downloadUpload($clean)->getStatusCode())->toBe(200)
        ->and(AuditLog::query()->where('action', 'file.scanned')->sole())
        ->subject_id->toBe($clean->id)
        ->properties->toMatchArray(['status' => 'clean']);
})->with('uploads');

it('deletes an infected file, raises a critical alert and never serves it', function (Closure $upload) {
    scansAs(ScanResult::infected('Eicar-Test-Signature'));
    $infected = $upload();
    $file = $infected->scannedFile();

    $alert = Alert::query()->sole();
    expect($infected->scanStatus())->toBe(AssetScanStatus::Infected)
        ->and(Storage::disk('local')->exists($file['path']))->toBeFalse()
        ->and($alert)->severity->toBe(AlertSeverity::Critical)->key->toBe('file.infected.'.$infected->getMorphClass().'.'.$infected->id)
        ->and($alert->message)->toContain($file['name'])->toContain('Eicar-Test-Signature')
        ->and(fn () => downloadUpload($infected))->toThrow(ValidationException::class, 'Malware was found');
})->with('uploads');

it('holds back files while no scanner is configured, unless unscanned files are allowed', function (Closure $upload) {
    $unscanned = $upload();

    expect($unscanned->scanStatus())->toBe(AssetScanStatus::NotScanned)
        ->and(fn () => downloadUpload($unscanned))->toThrow(ValidationException::class, 'has not been checked for malware');

    config(['fynnhub.assets.allow_unscanned' => true]);

    expect(downloadUpload($unscanned)->getStatusCode())->toBe(200);
})->with('uploads');

it('retries an unreachable scanner and holds the file back as failed after the last attempt', function (Closure $upload) {
    scansAs(ScanResult::failed('The scanner could not be reached.'));
    $retrying = $upload();

    expect($retrying->scanStatus())->toBe(AssetScanStatus::Pending);

    (new ScanUpload($retrying::class, $retrying->id, $retrying->scannedFile()['path']))->failed(new RuntimeException('timed out'));
    $failed = $retrying->fresh();

    expect($failed->scanStatus())->toBe(AssetScanStatus::Failed)
        ->and(Alert::query()->where('key', 'asset.scan_failed')->sole()->severity)->toBe(AlertSeverity::Warning)
        ->and(fn () => downloadUpload($failed))->toThrow(ValidationException::class, 'malware check of the file failed');
})->with('uploads');

it('scans a replaced receipt and clears the scan with a removed one', function () {
    scansAs(ScanResult::clean());
    $expense = expenseWithReceipt();

    Queue::fake();
    Storage::disk('local')->put('expense-receipts/1/corrected.pdf', '%PDF-1.4 corrected');
    $expense->update(['receipt_path' => 'expense-receipts/1/corrected.pdf']);

    expect($expense->fresh()->scanStatus())->toBe(AssetScanStatus::Pending);
    Queue::assertPushed(ScanUpload::class, fn (ScanUpload $job): bool => $job->path === 'expense-receipts/1/corrected.pdf');

    $expense->update(['description' => 'Product shoot, day 2']);
    Queue::assertPushed(ScanUpload::class, 1);
    Storage::disk('local')->assertExists('expense-receipts/1/corrected.pdf');

    $expense->update(['receipt_path' => null]);

    expect($expense->fresh())->receipt_scan_status->toBeNull()->receipt_scanned_at->toBeNull()
        ->and(Expense::factory()->create()->scanStatus())->toBeNull();
    Queue::assertPushed(ScanUpload::class, 1);
});

it('scans a new file only once its record is saved', function (Closure $upload) {
    scansAs(ScanResult::infected('Eicar-Test-Signature'));

    try {
        DB::transaction(function () use ($upload): void {
            $upload();

            throw new RuntimeException('The form failed after the upload.');
        });
    } catch (RuntimeException) {
    }

    expect(Storage::disk('local')->allFiles())->not->toBeEmpty()
        ->and(Alert::query()->count())->toBe(0);
})->with('uploads');

it('shows the scan on the record it was given', function () {
    Queue::fake();
    $document = uploadClientDocument();

    app(UploadScans::class)->apply($document, $document->path, ScanResult::clean());

    expect($document->scanStatus())->toBe(AssetScanStatus::Clean);
});

it('holds back a receipt whose scan was never recorded', function () {
    $expense = expenseWithReceipt();
    $expense->forceFill(['receipt_scan_status' => null])->saveQuietly();

    expect(fn () => downloadUpload($expense))->toThrow(ValidationException::class, 'has not been checked for malware');
});

it('ignores the result for a receipt that was replaced while it was being scanned', function () {
    Queue::fake();
    $expense = expenseWithReceipt();
    Storage::disk('local')->put('expense-receipts/1/corrected.pdf', '%PDF-1.4 corrected');
    $expense->update(['receipt_path' => 'expense-receipts/1/corrected.pdf']);
    Queue::assertPushed(ScanUpload::class, 2);

    scansAs(ScanResult::infected('Eicar-Test-Signature'));
    app()->call([new ScanUpload(Expense::class, $expense->id, 'expense-receipts/1/shoot.pdf'), 'handle']);

    expect(app(UploadScans::class)->apply($expense, 'expense-receipts/1/shoot.pdf', ScanResult::clean()))->toBeFalse()
        ->and($expense->fresh()->scanStatus())->toBe(AssetScanStatus::Pending)
        ->and(Storage::disk('local')->exists('expense-receipts/1/corrected.pdf'))->toBeTrue()
        ->and(Alert::query()->count())->toBe(0);
});

it('leaves a file alone once its scan is clean', function () {
    scansAs(ScanResult::clean());
    $document = uploadClientDocument();

    scansAs(ScanResult::infected('Eicar-Test-Signature'));
    app()->call([new ScanUpload(ClientDocument::class, $document->id, $document->path), 'handle']);
    (new ScanUpload(ClientDocument::class, $document->id, $document->path))->failed(new RuntimeException('timed out'));

    expect($document->fresh()->scanStatus())->toBe(AssetScanStatus::Clean)
        ->and(Storage::disk('local')->exists($document->path))->toBeTrue();
});

it('refuses to scan a record that does not hold an upload', function () {
    $document = ClientDocument::factory()->create(['scan_status' => AssetScanStatus::Pending]);
    scansAs(ScanResult::infected('Eicar-Test-Signature'));

    app()->call([new ScanUpload(User::class, $this->user->id, $document->path), 'handle']);

    expect($document->fresh()->scanStatus())->toBe(AssetScanStatus::Pending)
        ->and(Alert::query()->count())->toBe(0);
});

it('rescans documents and receipts that were not scanned once a scanner is configured', function () {
    $document = uploadClientDocument();
    $expense = expenseWithReceipt();
    $legacy = Expense::factory()->create();
    $legacy->forceFill(['receipt_scan_status' => AssetScanStatus::NotScanned])->saveQuietly();
    scansAs(ScanResult::clean());
    $cleanReceipt = expenseWithReceipt('expense-receipts/1/clean.pdf');
    $cleanDocument = ClientDocument::factory()->create();
    Queue::fake();

    $this->artisan('fynnhub:assets-rescan')->expectsOutputToContain('2 files queued for scanning.')->assertSuccessful();

    expect($document->fresh()->scanStatus())->toBe(AssetScanStatus::Pending)
        ->and($expense->fresh()->scanStatus())->toBe(AssetScanStatus::Pending)
        ->and($legacy->fresh()->scanStatus())->toBe(AssetScanStatus::NotScanned)
        ->and($cleanReceipt->fresh()->scanStatus())->toBe(AssetScanStatus::Clean)
        ->and($cleanDocument->fresh()->scanStatus())->toBe(AssetScanStatus::Clean);

    Queue::pushed(ScanUpload::class)->each(fn (ScanUpload $job) => app()->call([$job, 'handle']));

    expect($document->fresh()->scanStatus())->toBe(AssetScanStatus::Clean)
        ->and($expense->fresh()->scanStatus())->toBe(AssetScanStatus::Clean);
});

it('scans each upload within its own organization, whichever tenant the worker is in', function () {
    Queue::fake();
    $document = uploadClientDocument();
    scansAs(ScanResult::infected('Eicar-Test-Signature'));

    TenantContext::run(null, fn () => app()->call([new ScanUpload(ClientDocument::class, $document->id, $document->path), 'handle']));

    expect(Alert::query()->withoutGlobalScopes()->sole()->organization_id)->toBe($this->organization->id)
        ->and(AuditLog::query()->withoutGlobalScopes()->where('action', 'file.scanned')->sole()->organization_id)->toBe($this->organization->id)
        ->and(TenantContext::id())->toBe($this->organization->id);
});
