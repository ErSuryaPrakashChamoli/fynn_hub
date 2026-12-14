<?php

namespace App\Services\Content\Scanning;

/**
 * Used when no scanner is configured: nothing is scanned, so files stay
 * quarantined unless unscanned files are explicitly allowed.
 */
class DisabledScanner implements MalwareScanner
{
    public function scan(string $disk, string $path): ScanResult
    {
        return ScanResult::notScanned();
    }
}
