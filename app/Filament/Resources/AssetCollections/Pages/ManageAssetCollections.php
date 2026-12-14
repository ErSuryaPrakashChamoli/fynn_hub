<?php

namespace App\Filament\Resources\AssetCollections\Pages;

use App\Filament\Resources\AssetCollections\AssetCollectionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAssetCollections extends ManageRecords
{
    protected static string $resource = AssetCollectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
