<?php

namespace App\Enums;

use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasLabel;

/**
 * How an organization's invoices are taxed. GST splits each line's tax
 * into CGST and SGST within the seller's state and charges IGST across
 * states or abroad; simple adds one named tax (VAT, sales tax); none
 * adds no tax.
 */
enum TaxMode: string implements HasDescription, HasLabel
{
    case Gst = 'gst';
    case Simple = 'simple';
    case None = 'none';

    public function getLabel(): string
    {
        return match ($this) {
            self::Gst => 'GST (India)',
            self::Simple => 'One named tax',
            self::None => 'No tax',
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Gst => 'CGST and SGST when the client is in your state, IGST otherwise. Needs your GSTIN and state.',
            self::Simple => 'One tax line, such as VAT or sales tax, at each line\'s rate.',
            self::None => 'Invoices carry no tax.',
        };
    }
}
