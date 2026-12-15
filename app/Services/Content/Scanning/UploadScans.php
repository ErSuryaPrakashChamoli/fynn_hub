<?php

namespace App\Services\Content\Scanning;

use App\Enums\AlertSeverity;
use App\Enums\AssetScanStatus;
use App\Jobs\ScanUpload;
use App\Services\Audit\AuditLogger;
use App\Services\Monitoring\AlertManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Quarantines client documents and expense receipts until their malware
 * scan passes: queues the scan, keeps its outcome on the record, deletes
 * an infected file and raises a critical alert, and refuses a download
 * until the file is clean (or unscanned files are allowed).
 */
class UploadScans
{
    public function __construct(private AuditLogger $audit, private AlertManager $alerts) {}

    /**
     * Queue the scan of the record's file for when the current transaction
     * commits. The record already shows the file as being scanned.
     */
    public function queue(Model&ScannedUpload $upload): void
    {
        $file = $upload->scannedFile();

        if ($file === null) {
            return;
        }

        ScanUpload::dispatch($upload::class, (int) $upload->getKey(), $file['path'])->afterCommit();
    }

    /**
     * Keep the outcome of scanning the file at $path. A result for a file
     * the record no longer holds (a receipt replaced while it was being
     * scanned) is ignored: the new file has a scan of its own.
     */
    public function apply(Model&ScannedUpload $upload, string $path, ScanResult $result): bool
    {
        $file = DB::transaction(function () use ($upload, $path, $result): ?array {
            /** @var (Model&ScannedUpload)|null $locked */
            $locked = $upload->newQueryWithoutScopes()->lockForUpdate()->find($upload->getKey());

            if ($locked === null || ($locked->scannedFile()['path'] ?? null) !== $path) {
                return null;
            }

            $locked->fillScan($result->status, $result->detail);
            $locked->saveQuietly();

            $this->audit->log('file.scanned', $locked->scannedFileLabel().': '.$result->status->getLabel(), $locked, [
                'status' => $result->status->value,
                'detail' => $result->detail,
            ]);

            $upload->setRawAttributes($locked->getAttributes(), true);

            return $locked->scannedFile();
        });

        if ($file === null) {
            return false;
        }

        if ($result->status === AssetScanStatus::Infected) {
            Storage::disk($file['disk'])->delete($file['path']);

            $this->alerts->raise(
                'file.infected.'.$upload->getMorphClass().'.'.$upload->getKey(),
                AlertSeverity::Critical,
                'Malware found in an uploaded file',
                "{$upload->scannedFileLabel()} (\"{$file['name']}\", {$result->detail}) was deleted before anyone could download it.",
                context: ['type' => $upload->getMorphClass(), 'id' => $upload->getKey()],
            );
        }

        if ($result->status === AssetScanStatus::Failed) {
            $this->alerts->raise(
                'asset.scan_failed',
                AlertSeverity::Warning,
                'Uploaded files could not be scanned',
                "The malware scanner could not check {$upload->scannedFileLabel()} (\"{$file['name']}\"): {$result->detail} It is held back until a scan passes (fynnhub:assets-rescan).",
                context: ['type' => $upload->getMorphClass(), 'id' => $upload->getKey()],
            );
        }

        return true;
    }

    /**
     * @throws ValidationException when the file may not be served yet, or at all
     */
    public function ensureUsable(ScannedUpload $upload): void
    {
        $status = $upload->scanStatus() ?? AssetScanStatus::NotScanned;

        if ($status->isUsable()) {
            return;
        }

        throw ValidationException::withMessages(['file' => match ($status) {
            AssetScanStatus::Pending => 'The file is still being checked for malware. Try again in a minute.',
            AssetScanStatus::Infected => 'Malware was found in the file, so it was deleted. Upload a clean copy.',
            AssetScanStatus::Failed => 'The malware check of the file failed, so it is held back. An administrator can scan it again.',
            default => 'The file has not been checked for malware, so it is held back until a scanner is set up.',
        }]);
    }
}
