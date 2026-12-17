<?php

namespace App\Filament\Resources\DltEntities\Pages;

use App\Filament\Resources\DltEntities\DltEntityResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDltEntities extends ListRecords
{
    protected static string $resource = DltEntityResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
