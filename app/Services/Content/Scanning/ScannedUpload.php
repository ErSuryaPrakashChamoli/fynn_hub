<?php

namespace App\Services\Content\Scanning;

use App\Enums\AssetScanStatus;

/**
 * A record holding one uploaded file that is checked for malware before
 * anyone may download it: a client document or an expense receipt.
 */
interface ScannedUpload
{
    /**
     * The stored file: its disk, path and the name it was uploaded with;
     * null when the record has no file.
     *
     * @return array{disk: string, path: string, name: string}|null
     */
    public function scannedFile(): ?array;

    public function scanStatus(): ?AssetScanStatus;

    /**
     * Keep a scan's outcome on the record (not saved).
     */
    public function fillScan(?AssetScanStatus $status, ?string $detail = null): void;

    /**
     * What the file is, for the audit trail and alerts: Receipt for "Taxi".
     */
    public function scannedFileLabel(): string;
}
