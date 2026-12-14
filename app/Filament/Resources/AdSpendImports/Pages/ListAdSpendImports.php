<?php

namespace App\Filament\Resources\AdSpendImports\Pages;

use App\Filament\Resources\AdSpendImports\AdSpendImportResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAdSpendImports extends ListRecords
{
    protected static string $resource = AdSpendImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Import spend'),
        ];
    }
}
