<?php

namespace App\Filament\Resources\AdAccounts\Pages;

use App\Enums\AdDataSource;
use App\Enums\AdPlatform;
use App\Filament\Resources\AdAccounts\AdAccountResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\AdAccount;
use App\Models\MetaConnection;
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

        $isApi = ($data['source'] ?? null) === AdDataSource::MetaApi || ($data['source'] ?? null) === AdDataSource::MetaApi->value;
        $isMeta = ($data['platform'] ?? null) === AdPlatform::Meta || ($data['platform'] ?? null) === AdPlatform::Meta->value;

        if ($isApi && (! $isMeta || ! MetaConnection::query()->whereKey($data['meta_connection_id'] ?? null)->where('is_active', true)->exists())) {
            throw ValidationException::withMessages(['data.meta_connection_id' => 'Choose an active Meta Business token.']);
        }

        if (AdAccount::query()->where('platform', $data['platform'])->where('external_id', $data['external_id'] ?? null)->whereNotNull('external_id')->exists()) {
            throw ValidationException::withMessages(['data.external_id' => 'This ad account is already set up.']);
        }

        return [
            ...$data,
            'meta_connection_id' => $isApi ? $data['meta_connection_id'] : null,
            'created_by_user_id' => Filament::auth()->id(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
