<?php

namespace App\Filament\Resources\AdAccounts\Pages;

use App\Filament\Resources\AdAccounts\AdAccountResource;
use App\Models\AdAccount;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * @property AdAccount $record
 */
class ViewAdAccount extends ViewRecord
{
    protected static string $resource = AdAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            AdAccountResource::importAction()->record($this->record),
            AdAccountResource::syncAction()->record($this->record),
            EditAction::make(),
        ];
    }
}
