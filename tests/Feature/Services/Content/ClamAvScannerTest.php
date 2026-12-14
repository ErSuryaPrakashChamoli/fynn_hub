<?php

use App\Enums\AssetScanStatus;
use App\Services\Content\Scanning\ClamAvScanner;
use App\Services\Content\Scanning\ScanResult;
use Illuminate\Support\Facades\Storage;

/**
 * Scan a file over a socket pair, with clamd's reply already waiting.
 *
 * @return array{0: ScanResult, 1: string}
 */
function scanOverSocketPair(string $content, string $reply, int $chunkBytes = 4): array
{
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($server, $reply);
    $file = fopen('php://memory', 'r+');
    fwrite($file, $content);
    rewind($file);

    $result = (new ClamAvScanner('unix:///unused', 5, $chunkBytes))->scanStream($client, $file);
    fclose($client);
    $sent = stream_get_contents($server);
    fclose($server);

    return [$result, $sent];
}

it('streams the file to clamd in length-prefixed chunks', function () {
    [$result, $sent] = scanOverSocketPair('abcdefghij', "stream: OK\0");

    expect($result->status)->toBe(AssetScanStatus::Clean)
        ->and($sent)->toBe("zINSTREAM\0".pack('N', 4).'abcd'.pack('N', 4).'efgh'.pack('N', 2).'ij'.pack('N', 0));
});

it('reads clamd\'s verdict, treating anything unclear as a failure', function (string $reply, AssetScanStatus $status, ?string $detail) {
    [$result] = scanOverSocketPair('file', $reply);

    expect($result->status)->toBe($status)
        ->and($result->detail)->toBe($detail);
})->with([
    'infected' => ["stream: Win.Test.EICAR_HDB-1 FOUND\0", AssetScanStatus::Infected, 'Win.Test.EICAR_HDB-1'],
    'over the size limit' => ["INSTREAM size limit exceeded. ERROR\0", AssetScanStatus::Failed, 'The scanner answered: INSTREAM size limit exceeded. ERROR'],
    'no answer' => ['', AssetScanStatus::Failed, 'The scanner gave no answer.'],
]);

it('fails, never passes, when clamd cannot be reached', function () {
    Storage::fake('local');
    Storage::disk('local')->put('assets/file.pdf', '%PDF-1.4');

    $result = (new ClamAvScanner('unix:///nonexistent/clamd.sock', 1))->scan('local', 'assets/file.pdf');

    expect($result->status)->toBe(AssetScanStatus::Failed)
        ->and($result->detail)->toStartWith('The scanner could not be reached');
});
