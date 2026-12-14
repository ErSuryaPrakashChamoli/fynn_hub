<?php

namespace App\Filament\Resources\Prospects\Pages;

use App\Filament\Resources\Prospects\ProspectResource;
use App\Models\Prospect;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

/**
 * @property Prospect $record
 */
class EditProspect extends EditRecord
{
    protected static string $resource = ProspectResource::class;

    /**
     * A won or lost prospect is history: it is reopened, not edited.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        abort_unless($this->record->stage->isOpen(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
