<?php

namespace App\Filament\Resources\AdAccounts\Pages;

use App\Enums\AdPlatform;
use App\Filament\Resources\AdAccounts\AdAccountResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\AdAccount;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property AdAccount $record
 */
class CreateAdAccount extends CreateRecord
{
    protected static string $resource = AdAccountResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        $platform = $data['platform'] instanceof AdPlatform ? $data['platform'] : AdPlatform::from((string) $data['platform']);
        $settings = AdAccountResource::sourceSettings($data, $platform);

        if ($settings['external_id'] !== null && AdAccount::query()->where('platform', $platform)->where('external_id', $settings['external_id'])->exists()) {
            throw ValidationException::withMessages(['data.external_id' => 'This ad account is already set up.']);
        }

        return [
            ...$data,
            ...$settings,
            'created_by_user_id' => Filament::auth()->id(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
