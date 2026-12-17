<?php

namespace App\Filament\Resources\MessageTemplates\Pages;

use App\Enums\MessageChannel;
use App\Filament\Resources\MessageTemplates\MessageTemplateResource;
use App\Models\MessageTemplate;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property MessageTemplate $record
 */
class EditMessageTemplate extends EditRecord
{
    protected static string $resource = MessageTemplateResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * Channel, purpose and client stay as created.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (MessageTemplate::query()->where('workspace_id', $this->record->workspace_id)->where('name', $data['name'])->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another template for this client has this name.']);
        }

        $email = $this->record->channel === MessageChannel::Email;
        $sms = $this->record->channel === MessageChannel::Sms;
        $whatsApp = $this->record->channel === MessageChannel::WhatsApp;

        $attributes = [
            'name' => $data['name'],
            'subject' => $email ? $data['subject'] : null,
            'body' => $data['body'],
            'provider_template' => $email ? null : trim((string) $data['provider_template']),
            'sms_header_id' => $sms ? $data['sms_header_id'] : null,
            'dlt_text' => $sms ? $data['dlt_text'] : null,
            'whatsapp_language' => $whatsApp ? trim((string) $data['whatsapp_language']) : null,
            'whatsapp_category' => $whatsApp ? $data['whatsapp_category'] : null,
            'whatsapp_parameters' => $whatsApp ? $data['whatsapp_parameters'] : null,
            'is_active' => (bool) ($data['is_active'] ?? $this->record->is_active),
        ];

        MessageTemplateResource::ensureRegistered($this->record->replicate()->fill($attributes));

        return $attributes;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
