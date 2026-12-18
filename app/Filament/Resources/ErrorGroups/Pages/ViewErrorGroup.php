<?php

namespace App\Filament\Resources\ErrorGroups\Pages;

use App\Filament\Resources\ErrorGroups\ErrorGroupResource;
use App\Models\ErrorGroup;
use Filament\Resources\Pages\ViewRecord;

class ViewErrorGroup extends ViewRecord
{
    protected static string $resource = ErrorGroupResource::class;

    public function getTitle(): string
    {
        /** @var ErrorGroup $group */
        $group = $this->record;

        return $group->name();
    }

    protected function getHeaderActions(): array
    {
        return ErrorGroupResource::actions();
    }
}
