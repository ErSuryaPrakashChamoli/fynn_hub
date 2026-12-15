<?php

namespace App\Filament\Resources\Websites\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Websites\WebsiteResource;
use App\Models\Website;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateWebsite extends CreateRecord
{
    protected static string $resource = WebsiteResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        if (Website::query()->where('workspace_id', $data['workspace_id'])->where('domain', $data['domain'])->exists()) {
            throw ValidationException::withMessages(['data.domain' => "{$data['domain']} is already measured for this client."]);
        }

        return [...$data, 'site_key' => Website::newSiteKey(), 'created_by_user_id' => Filament::auth()->id()];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
