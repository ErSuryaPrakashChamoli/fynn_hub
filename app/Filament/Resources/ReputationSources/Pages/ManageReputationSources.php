<?php

namespace App\Filament\Resources\ReputationSources\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ReputationSources\ReputationSourceResource;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Validation\ValidationException;

class ManageReputationSources extends ManageRecords
{
    protected static string $resource = ReputationSourceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->mutateDataUsing(function (array $data): array {
                    if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
                        throw ValidationException::withMessages(['workspace_id' => 'Choose one of your clients.']);
                    }

                    return [...$data, 'name' => trim((string) $data['name']), 'is_active' => true, 'created_by_user_id' => Filament::auth()->id()];
                }),
        ];
    }
}
