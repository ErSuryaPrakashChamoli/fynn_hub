<?php

namespace App\Filament\Resources\OutcomeImports\Pages;

use App\Filament\Resources\OutcomeImports\OutcomeImportResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOutcomeImports extends ListRecords
{
    protected static string $resource = OutcomeImportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Import outcomes'),
        ];
    }
}
