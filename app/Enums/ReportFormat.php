<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The file a report is exported or sent as.
 */
enum ReportFormat: string implements HasLabel
{
    case Excel = 'xlsx';
    case Csv = 'csv';

    public function getLabel(): string
    {
        return match ($this) {
            self::Excel => 'Excel (.xlsx)',
            self::Csv => 'CSV',
        };
    }

    public function extension(): string
    {
        return $this->value;
    }
}
