<?php

namespace App\Filament\Resources\DltEntities\Pages;

use App\Filament\Resources\DltEntities\DltEntityResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditDltEntity extends EditRecord
{
    protected static string $resource = DltEntityResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
