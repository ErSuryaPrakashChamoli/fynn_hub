<?php

namespace App\Models;

use App\Concerns\BelongsToOrganization;
use App\Concerns\BelongsToWorkspace;
use App\Concerns\RecordsAuditTrail;
use App\Enums\MessageChannel;
use App\Enums\MessagePurpose;
use App\Enums\WhatsAppCategory;
use App\Enums\WhatsAppParameters;
use Database\Factories\MessageTemplateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A message written once and sent to many: an email (subject and body) or a
 * text for SMS or WhatsApp, with merge fields such as {{first_name}}.
 * `provider_template` names the template registered with the provider where
 * one is required (a WhatsApp template, an SMS DLT template ID); an SMS
 * template also names its DLT header and the text as registered; a WhatsApp
 * template its approved language, category and how its variables are written.
 */
#[Fillable(['organization_id', 'workspace_id', 'name', 'channel', 'purpose', 'subject', 'body', 'provider_template', 'sms_header_id', 'dlt_text', 'whatsapp_language', 'whatsapp_category', 'whatsapp_parameters', 'is_active', 'created_by_user_id'])]
class MessageTemplate extends Model
{
    /** @use HasFactory<MessageTemplateFactory> */
    use BelongsToOrganization, BelongsToWorkspace, HasFactory, RecordsAuditTrail;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => MessageChannel::class,
            'purpose' => MessagePurpose::class,
            'whatsapp_category' => WhatsAppCategory::class,
            'whatsapp_parameters' => WhatsAppParameters::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<SmsHeader, $this>
     */
    public function smsHeader(): BelongsTo
    {
        return $this->belongsTo(SmsHeader::class);
    }

    /**
     * @return HasMany<Campaign, $this>
     */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }
}
