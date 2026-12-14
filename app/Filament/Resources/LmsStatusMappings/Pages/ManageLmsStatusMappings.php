<?php

namespace App\Filament\Resources\LmsStatusMappings\Pages;

use App\Filament\Resources\LmsStatusMappings\LmsStatusMappingResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageLmsStatusMappings extends ManageRecords
{
    protected static string $resource = LmsStatusMappingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
