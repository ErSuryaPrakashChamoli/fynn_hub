<?php

namespace App\Filament\Resources\Deliverables\Pages;

use App\Filament\Resources\Deliverables\Actions\DeliverableActions;
use App\Filament\Resources\Deliverables\DeliverableResource;
use App\Models\Deliverable;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * @property Deliverable $record
 */
class ViewDeliverable extends ViewRecord
{
    protected static string $resource = DeliverableResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ...array_map(fn ($action) => $action->after(fn () => $this->record->refresh()), DeliverableActions::all()),
            EditAction::make()->visible(fn (): bool => $this->record->status->isOutstanding()),
        ];
    }
}
