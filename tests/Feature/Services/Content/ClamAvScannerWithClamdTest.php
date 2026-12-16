<?php

use App\Enums\AlertSeverity;
use App\Enums\AssetScanStatus;
use App\Models\Alert;
use App\Models\User;
use App\Services\Content\AssetLibrary;
use App\Services\Content\Scanning\ClamAvScanner;
use App\Services\Platform\WorkspaceManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(LazilyRefreshDatabase::class);

/*
 * These tests scan with a real ClamAV daemon at FLI_TEST_CLAMD_SOCKET
 * (unix:///path/clamd.sock or tcp://host:3310) whose StreamMaxLength is
 * FLI_TEST_CLAMD_STREAM_MAX_BYTES and whose database detects the EICAR
 * test file. CI starts such a daemon; on a machine without one they are
 * skipped, and ClamAvScannerTest still covers the protocol over a socket
 * pair.
 */
beforeEach(function () {
    $this->socket = getenv('FLI_TEST_CLAMD_SOCKET') ?: null;
    $this->streamLimit = (int) (getenv('FLI_TEST_CLAMD_STREAM_MAX_BYTES') ?: 0);

    if ($this->socket === null || $this->streamLimit <= 0) {
        $this->markTestSkipped('Needs clamd: set FLI_TEST_CLAMD_SOCKET and FLI_TEST_CLAMD_STREAM_MAX_BYTES (CI does).');
    }

    Storage::fake('local');
});

/**
 * The EICAR anti-virus test file: harmless, and detected by every scanner.
 */
function eicar(): string
{
    return 'X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';
}

it('tells a clean file from the EICAR test file, whatever the chunk size', function (int $chunkBytes) {
    Storage::disk('local')->put('scan/clean.bin', str_repeat('FynnHub clean bytes ', 75_000));
    Storage::disk('local')->put('scan/eicar.txt', eicar());
    $scanner = new ClamAvScanner($this->socket, 30, $chunkBytes);

    $clean = $scanner->scan('local', 'scan/clean.bin');
    $infected = $scanner->scan('local', 'scan/eicar.txt');

    expect($clean->status)->toBe(AssetScanStatus::Clean)
        ->and($infected->status)->toBe(AssetScanStatus::Infected)
        ->and($infected->detail)->toStartWith('Eicar-Test-Signature');
})->with([
    'in 16-byte chunks' => [16],
    'in one chunk' => [1_048_576],
]);

it('fails a file larger than clamd accepts rather than passing it', function () {
    Storage::disk('local')->put('scan/large.bin', str_repeat('a', $this->streamLimit + 1));

    $result = (new ClamAvScanner($this->socket, 30, 1_048_576))->scan('local', 'scan/large.bin');

    expect($result->status)->toBe(AssetScanStatus::Failed)
        ->and($result->detail)->toContain('size limit exceeded');
});

it('deletes an uploaded EICAR file before anyone can download it, and raises an alert', function () {
    config(['fynnhub.assets.scanner' => 'clamav', 'fynnhub.assets.clamav.socket' => $this->socket]);
    $path = 'assets/'.$this->organization->id.'/eicar.txt';
    Storage::disk('local')->put($path, eicar());

    $asset = app(AssetLibrary::class)->create(
        ['workspace_id' => app(WorkspaceManager::class)->defaultFor($this->organization->id)->id, 'title' => 'Test file', 'rights' => 'owned'],
        $path,
        'eicar.txt',
        User::factory()->admin()->create(),
    );

    expect($asset->versions()->sole())->scan_status->toBe(AssetScanStatus::Infected)->scan_detail->toStartWith('Eicar-Test-Signature')
        ->and($asset->fresh()->current_version_id)->toBeNull()
        ->and(Storage::disk('local')->exists($path))->toBeFalse()
        ->and(Alert::query()->sole())->severity->toBe(AlertSeverity::Critical);
});
