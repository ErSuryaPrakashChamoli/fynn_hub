<?php

namespace App\Filament\Resources\ContentItems\Pages;

use App\Enums\ContentStage;
use App\Filament\Resources\ContentItems\Actions\ContentActions;
use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Models\ContentItem;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * @property ContentItem $record
 */
class ViewContentItem extends ViewRecord
{
    protected static string $resource = ContentItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...array_map(fn ($action) => $action->after(fn () => $this->record->refresh()), ContentActions::all()),
            EditAction::make()->visible(fn (): bool => $this->record->stage !== ContentStage::Archived),
        ];
    }
}
