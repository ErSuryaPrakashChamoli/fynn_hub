<?php

namespace App\Filament\Resources\MetaConnections\Pages;

use App\Filament\Resources\MetaConnections\MetaConnectionResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditMetaConnection extends EditRecord
{
    protected static string $resource = MetaConnectionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * A new token has not been checked yet.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (filled($data['access_token'] ?? null)) {
            $data['status'] = 'unchecked';
            $data['scopes'] = null;
            $data['last_error'] = null;
        }

        return $data;
    }
}
