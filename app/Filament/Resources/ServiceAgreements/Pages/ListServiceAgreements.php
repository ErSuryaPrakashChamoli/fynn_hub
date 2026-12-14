<?php

namespace App\Filament\Resources\ServiceAgreements\Pages;

use App\Filament\Resources\ServiceAgreements\ServiceAgreementResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListServiceAgreements extends ListRecords
{
    protected static string $resource = ServiceAgreementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
