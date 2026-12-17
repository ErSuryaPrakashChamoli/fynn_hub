<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Where a consent record came from: the evidence kept with it differs.
 */
enum ConsentSource: string implements HasLabel
{
    case PartnerApi = 'partner_api';
    case Website = 'website';
    case MetaLeadForm = 'meta_lead_form';
    case Import = 'import';
    case Operator = 'operator';
    case Unsubscribe = 'unsubscribe';
    case ChannelOptOut = 'channel_opt_out';

    public function getLabel(): string
    {
        return match ($this) {
            self::PartnerApi => 'Partner API',
            self::Website => 'Website form',
            self::MetaLeadForm => 'Meta lead form',
            self::Import => 'Spreadsheet import',
            self::Operator => 'Recorded by a team member',
            self::Unsubscribe => 'Unsubscribe link',
            self::ChannelOptOut => 'Opted out on the channel (such as replying STOP)',
        };
    }
}
