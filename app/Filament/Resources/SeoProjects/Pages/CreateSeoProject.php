<?php

namespace App\Filament\Resources\SeoProjects\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\SeoProjects\SeoProjectResource;
use App\Models\SeoProject;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property SeoProject $record
 */
class CreateSeoProject extends CreateRecord
{
    protected static string $resource = SeoProjectResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        $domain = SeoProject::normaliseDomain((string) $data['start_url']);

        if (SeoProject::query()->where('workspace_id', $data['workspace_id'])->where('domain', $domain)->exists()) {
            throw ValidationException::withMessages(['data.start_url' => "{$domain} is already tracked for this client."]);
        }

        return [...$data, 'domain' => $domain, 'created_by_user_id' => Filament::auth()->id()];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
