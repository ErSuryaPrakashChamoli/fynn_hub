<?php

namespace App\Filament\Resources\CreatorCampaigns\Pages;

use App\Filament\Resources\CreatorCampaigns\CreatorCampaignResource;
use App\Models\CreatorCampaign;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

/**
 * @property CreatorCampaign $record
 */
class EditCreatorCampaign extends EditRecord
{
    protected static string $resource = CreatorCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * The client, currency and tracking code stay as created.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, ['name', 'objective', 'starts_on', 'ends_on', 'budget', 'landing_url']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
