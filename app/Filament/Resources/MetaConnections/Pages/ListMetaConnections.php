<?php

namespace App\Filament\Resources\MetaConnections\Pages;

use App\Filament\Resources\MetaConnections\MetaConnectionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMetaConnections extends ListRecords
{
    protected static string $resource = MetaConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
