<?php

namespace App\Filament\Resources\CreatorCampaigns\Pages;

use App\Enums\CreatorCampaignStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\CreatorCampaigns\CreatorCampaignResource;
use App\Models\CreatorCampaign;
use App\Services\Creators\CreatorCampaigns;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property CreatorCampaign $record
 */
class CreateCreatorCampaign extends CreateRecord
{
    protected static string $resource = CreatorCampaignResource::class;

    /**
     * New campaigns start in planning, with a tracking code made from the
     * name when none was given.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        return [
            ...$data,
            'tracking_code' => $data['tracking_code'] ?? app(CreatorCampaigns::class)->campaignCode((string) $data['name']),
            'status' => CreatorCampaignStatus::Planning,
            'created_by_user_id' => Filament::auth()->id(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
