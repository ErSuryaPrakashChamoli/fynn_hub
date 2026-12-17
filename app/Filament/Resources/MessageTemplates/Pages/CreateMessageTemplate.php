<?php

namespace App\Filament\Resources\MessageTemplates\Pages;

use App\Enums\MessageChannel;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\MessageTemplates\MessageTemplateResource;
use App\Models\MessageTemplate;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateMessageTemplate extends CreateRecord
{
    protected static string $resource = MessageTemplateResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        if (MessageTemplate::query()->where('workspace_id', $data['workspace_id'])->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another template for this client has this name.']);
        }

        $channel = $data['channel'] instanceof MessageChannel ? $data['channel'] : MessageChannel::from((string) $data['channel']);
        $email = $channel === MessageChannel::Email;
        $sms = $channel === MessageChannel::Sms;
        $whatsApp = $channel === MessageChannel::WhatsApp;

        $attributes = [
            'workspace_id' => $data['workspace_id'],
            'name' => $data['name'],
            'channel' => $data['channel'],
            'purpose' => $data['purpose'],
            'subject' => $email ? $data['subject'] : null,
            'body' => $data['body'],
            'provider_template' => $email ? null : trim((string) $data['provider_template']),
            'sms_header_id' => $sms ? $data['sms_header_id'] : null,
            'dlt_text' => $sms ? $data['dlt_text'] : null,
            'whatsapp_language' => $whatsApp ? trim((string) $data['whatsapp_language']) : null,
            'whatsapp_category' => $whatsApp ? $data['whatsapp_category'] : null,
            'whatsapp_parameters' => $whatsApp ? $data['whatsapp_parameters'] : null,
            'is_active' => true,
            'created_by_user_id' => Filament::auth()->id(),
        ];

        MessageTemplateResource::ensureRegistered(new MessageTemplate($attributes));

        return $attributes;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
