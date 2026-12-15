<?php

use App\Enums\UserRole;
use App\Models\Expense;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Clients\ClientDocumentStore;
use App\Services\Content\Scanning\ScanResult;
use App\Services\Finance\ExpenseLedger;
use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

uses(LazilyRefreshDatabase::class);

/**
 * Point the s3 disk at an in-memory bucket: the AWS SDK builds and signs
 * every request as for a real S3-compatible service, and this handler
 * answers it instead of the network.
 *
 * @return ArrayObject<string, array{body: string, type: ?string}>
 */
function inMemoryBucket(): ArrayObject
{
    $objects = new ArrayObject;

    $handler = function (CommandInterface $command) use ($objects): PromiseInterface {
        $key = (string) ($command['Key'] ?? '');
        $missing = fn (): PromiseInterface => Create::rejectionFor(new S3Exception('Not Found', $command, ['code' => 'NotFound', 'response' => new Response(404)]));

        return match ($command->getName()) {
            'PutObject' => Create::promiseFor(new Result(tap([], function () use ($objects, $key, $command): void {
                $objects[$key] = ['body' => (string) $command['Body'], 'type' => $command['ContentType'] ?? null];
            }))),
            'HeadObject' => isset($objects[$key])
                ? Create::promiseFor(new Result(['ContentLength' => strlen($objects[$key]['body']), 'ContentType' => $objects[$key]['type'], 'LastModified' => now()]))
                : $missing(),
            'GetObject' => isset($objects[$key])
                ? Create::promiseFor(new Result(['Body' => Utils::streamFor($objects[$key]['body']), 'ContentLength' => strlen($objects[$key]['body']), 'ContentType' => $objects[$key]['type']]))
                : $missing(),
            'DeleteObject' => Create::promiseFor(new Result(tap([], function () use ($objects, $key): void {
                unset($objects[$key]);
            }))),
            default => throw new LogicException('Unexpected S3 call '.$command->getName()),
        };
    };

    config(['filesystems.disks.s3' => [
        'driver' => 's3',
        'key' => 'test-key',
        'secret' => 'test-secret',
        'region' => 'ap-south-1',
        'bucket' => 'fynnhub-test',
        'endpoint' => 'https://storage.example.test',
        'use_path_style_endpoint' => true,
        'throw' => true,
        'handler' => $handler,
    ]]);
    Storage::forgetDisk('s3');

    return $objects;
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
