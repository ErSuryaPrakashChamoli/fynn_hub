<?php

namespace App\Filament\Resources\ContentItems\Pages;

use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Models\Brand;
use App\Models\ContentItem;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Edits the brief and planning details. The draft changes only through
 * submissions, and the stage only through the workflow.
 *
 * @property ContentItem $record
 */
class EditContentItem extends EditRecord
{
    protected static string $resource = ContentItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (filled($data['brand_id'] ?? null) && ! Brand::query()->whereKey($data['brand_id'])->where('workspace_id', $this->record->workspace_id)->exists()) {
            throw ValidationException::withMessages(['data.brand_id' => 'Choose a brand of this client.']);
        }

        return Arr::only($data, ['brand_id', 'title', 'format', 'platforms', 'objective', 'brief', 'planned_publish_on', 'due_on', 'requires_client_approval']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
