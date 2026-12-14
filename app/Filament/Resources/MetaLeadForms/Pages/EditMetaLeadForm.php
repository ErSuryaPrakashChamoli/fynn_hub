<?php

namespace App\Filament\Resources\MetaLeadForms\Pages;

use App\Filament\Resources\MetaLeadForms\MetaLeadFormResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditMetaLeadForm extends EditRecord
{
    protected static string $resource = MetaLeadFormResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
