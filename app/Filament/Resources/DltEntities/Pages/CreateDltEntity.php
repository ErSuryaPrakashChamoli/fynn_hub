<?php

namespace App\Filament\Resources\DltEntities\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\DltEntities\DltEntityResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateDltEntity extends CreateRecord
{
    protected static string $resource = DltEntityResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        return [...$data, 'created_by_user_id' => Filament::auth()->id()];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
