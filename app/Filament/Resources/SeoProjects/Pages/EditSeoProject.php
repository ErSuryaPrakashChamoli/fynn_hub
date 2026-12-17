<?php

namespace App\Filament\Resources\SeoProjects\Pages;

use App\Filament\Resources\SeoProjects\SeoProjectResource;
use App\Models\SeoProject;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * @property SeoProject $record
 */
class EditSeoProject extends EditRecord
{
    protected static string $resource = SeoProjectResource::class;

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
        $domain = SeoProject::normaliseDomain((string) $data['start_url']);

        if (SeoProject::query()->where('workspace_id', $this->record->workspace_id)->where('domain', $domain)->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.start_url' => "{$domain} is already tracked for this client."]);
        }

        return [...Arr::only($data, ['name', 'start_url', 'is_active', 'audit_frequency']), 'domain' => $domain];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
