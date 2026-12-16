<?php

namespace App\Filament\Resources\Creators\Pages;

use App\Filament\Resources\Creators\CreatorResource;
use App\Models\Creator;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

/**
 * @property Creator $record
 */
class CreateCreator extends CreateRecord
{
    protected static string $resource = CreatorResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [...$data, 'is_active' => true, 'created_by_user_id' => Filament::auth()->id()];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
