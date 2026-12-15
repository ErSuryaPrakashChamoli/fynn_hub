<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an invoice stands. A draft can still change and has no number; an
 * issued invoice is fixed and only receives payments, or is voided while
 * nothing has been paid against it. Overdue is not a status: it is an
 * issued invoice past its due date.
 */
enum InvoiceStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Paid = 'paid';
    case Void = 'void';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Issued => 'Issued',
            self::Paid => 'Paid',
            self::Void => 'Void',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft, self::Void => 'gray',
            self::Issued => 'warning',
            self::Paid => 'success',
        };
    }
}
