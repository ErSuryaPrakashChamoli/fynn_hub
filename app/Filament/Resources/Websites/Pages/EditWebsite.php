<?php

namespace App\Filament\Resources\Websites\Pages;

use App\Filament\Resources\Websites\WebsiteResource;
use App\Models\Website;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * @property Website $record
 */
class EditWebsite extends EditRecord
{
    protected static string $resource = WebsiteResource::class;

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
        if (Website::query()->where('workspace_id', $this->record->workspace_id)->where('domain', $data['domain'])->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.domain' => "{$data['domain']} is already measured for this client."]);
        }

        return Arr::only($data, ['name', 'domain', 'allowed_origins', 'is_active']);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
