<?php

namespace App\Filament\Resources\IntegrationConnections\Pages;

use App\Filament\Resources\IntegrationConnections\IntegrationConnectionResource;
use App\Filament\Support\DomainRules;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Auth;

class ManageIntegrationConnections extends ManageRecords
{
    protected static string $resource = IntegrationConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Add connection')
                ->visible(fn (): bool => IntegrationConnectionResource::allowedTypes() !== [])
                ->mutateDataUsing(fn (array $data): array => DomainRules::attempt(fn (): array => [
                    ...IntegrationConnectionResource::prepareForSave($data, null),
                    'created_by' => Auth::id(),
                ])),
        ];
    }
}
