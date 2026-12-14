<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Why a reviewer rejected a lead. Reported per source as junk rate.
 */
enum RejectionReason: string implements HasLabel
{
    case Junk = 'junk';
    case Test = 'test';
    case FakeDetails = 'fake_details';
    case Duplicate = 'duplicate';
    case NotServiceable = 'not_serviceable';
    case NoConsent = 'no_consent';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Junk => 'Junk or spam',
            self::Test => 'Test lead',
            self::FakeDetails => 'Fake or wrong details',
            self::Duplicate => 'Duplicate of another lead',
            self::NotServiceable => 'Not serviceable',
            self::NoConsent => 'No consent to contact',
            self::Other => 'Other',
        };
    }
}
