<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * The malware scan result of an uploaded file. Files are quarantined
 * (never served) until clean, or until an organization without a scanner
 * explicitly allows unscanned files.
 */
enum AssetScanStatus: string implements HasColor, HasLabel
{
    case Pending = 'pending';
    case Clean = 'clean';
    case Infected = 'infected';
    case Failed = 'failed';
    case NotScanned = 'not_scanned';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Scanning',
            self::Failed => 'Scan failed',
            self::NotScanned => 'Not scanned',
            default => $this->name,
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Pending, self::NotScanned => 'warning',
            self::Clean => 'success',
            self::Infected, self::Failed => 'danger',
        };
    }

    /**
     * Whether a file with this result may be served and used.
     */
    public function isUsable(): bool
    {
        return $this === self::Clean
            || ($this === self::NotScanned && (bool) config('fynnhub.assets.allow_unscanned'));
    }

    /**
     * The results whose files may be served.
     *
     * @return list<string>
     */
    public static function usableValues(): array
    {
        return array_values(array_map(
            fn (self $status): string => $status->value,
            array_filter(self::cases(), fn (self $status): bool => $status->isUsable()),
        ));
    }
}
