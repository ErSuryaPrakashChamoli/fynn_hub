<?php

namespace App\Filament\Resources\Campaigns\Pages;

use App\Enums\CampaignStatus;
use App\Filament\Resources\Campaigns\CampaignResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\Campaign;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/**
 * Campaigns start as drafts; they are sent from their page.
 *
 * @property Campaign $record
 */
class CreateCampaign extends CreateRecord
{
    protected static string $resource = CampaignResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        return [
            'workspace_id' => $data['workspace_id'],
            'name' => $data['name'],
            'channel' => $data['channel'],
            'purpose' => $data['purpose'],
            'message_template_id' => $data['message_template_id'],
            'audience_segment_id' => $data['audience_segment_id'],
            'status' => CampaignStatus::Draft,
            'created_by_user_id' => Filament::auth()->id(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
