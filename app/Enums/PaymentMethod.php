<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a client paid. Payments are recorded by the team; only subscriptions
 * to FLI itself are paid online.
 */
enum PaymentMethod: string implements HasLabel
{
    case BankTransfer = 'bank_transfer';
    case Upi = 'upi';
    case Cheque = 'cheque';
    case Card = 'card';
    case Cash = 'cash';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::BankTransfer => 'Bank transfer (NEFT, RTGS, IMPS)',
            self::Upi => 'UPI',
            self::Cheque => 'Cheque',
            self::Card => 'Card',
            self::Cash => 'Cash',
            self::Other => 'Other',
        };
    }
}
