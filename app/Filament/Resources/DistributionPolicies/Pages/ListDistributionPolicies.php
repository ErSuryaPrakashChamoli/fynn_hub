<?php

namespace App\Filament\Resources\DistributionPolicies\Pages;

use App\Filament\Resources\DistributionPolicies\DistributionPolicyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDistributionPolicies extends ListRecords
{
    protected static string $resource = DistributionPolicyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New policy'),
        ];
    }
}
