<?php

namespace App\Services\Content\Scanning;

use App\Enums\AssetScanStatus;

/**
 * The outcome of a malware scan: clean, infected (with the signature
 * found), failed (the scanner could not give an answer) or not scanned (no
 * scanner configured).
 */
final readonly class ScanResult
{
    public function __construct(public AssetScanStatus $status, public ?string $detail = null) {}

    public static function clean(): self
    {
        return new self(AssetScanStatus::Clean);
    }

    public static function infected(string $signature): self
    {
        return new self(AssetScanStatus::Infected, mb_substr($signature, 0, 500));
    }

    public static function failed(string $reason): self
    {
        return new self(AssetScanStatus::Failed, mb_substr($reason, 0, 500));
    }

    public static function notScanned(): self
    {
        return new self(AssetScanStatus::NotScanned, 'No malware scanner is configured.');
    }
}
