<?php

namespace App\Filament\Resources\CreatorCampaigns\Pages;

use App\Filament\Resources\CreatorCampaigns\CreatorCampaignResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCreatorCampaigns extends ListRecords
{
    protected static string $resource = CreatorCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
