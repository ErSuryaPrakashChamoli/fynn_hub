<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum InboundChannel: string implements HasLabel
{
    case Website = 'website';
    case Partner = 'partner';
    case LmsEvent = 'lms_event';
    case MetaWebhook = 'meta_webhook';
    case MetaLead = 'meta_lead';
    case CsvImport = 'csv_import';
    case GoogleAdsLead = 'google_ads_lead';
    case WhatsAppWebhook = 'whatsapp_webhook';
    case WhatsAppReply = 'whatsapp_reply';
    case PaymentWebhook = 'payment_webhook';

    public function getLabel(): string
    {
        return match ($this) {
            self::LmsEvent => 'LMS event',
            self::MetaWebhook => 'Meta webhook',
            self::MetaLead => 'Meta lead',
            self::CsvImport => 'CSV import',
            self::GoogleAdsLead => 'Google Ads lead',
            self::WhatsAppWebhook => 'WhatsApp webhook',
            self::WhatsAppReply => 'WhatsApp reply or opt-out',
            default => str($this->name)->headline()->toString(),
        };
    }
}
