<?php

namespace App\Filament\Resources\ReputationItems\Pages;

use App\Filament\Resources\ReputationItems\ReputationItemResource;
use App\Filament\Resources\ReputationItems\Widgets\ReputationOverview;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListReputationItems extends ListRecords
{
    protected static string $resource = ReputationItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Add review or mention'),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            ReputationOverview::class,
        ];
    }
}
