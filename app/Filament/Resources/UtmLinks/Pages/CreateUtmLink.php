<?php

namespace App\Filament\Resources\UtmLinks\Pages;

use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\UtmLinks\UtmLinkResource;
use App\Models\UtmLink;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

class CreateUtmLink extends CreateRecord
{
    protected static string $resource = UtmLinkResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        $parameters = UtmLinkResource::parameters($data);
        $url = UtmLink::build((string) $data['base_url'], $parameters);

        if (mb_strlen($url) > 2000) {
            throw ValidationException::withMessages(['data.base_url' => 'The link would be longer than 2,000 characters. Shorten the page address or the tags.']);
        }

        return [
            'workspace_id' => $data['workspace_id'],
            'name' => $data['name'],
            'base_url' => trim((string) $data['base_url']),
            ...$parameters,
            'url' => $url,
            'created_by_user_id' => Filament::auth()->id(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
