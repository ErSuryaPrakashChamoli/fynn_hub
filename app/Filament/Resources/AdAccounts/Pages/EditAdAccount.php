<?php

namespace App\Filament\Resources\AdAccounts\Pages;

use App\Enums\AdDataSource;
use App\Filament\Resources\AdAccounts\AdAccountResource;
use App\Models\AdAccount;
use App\Models\MetaConnection;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * The client and platform of an account are fixed once it has spend.
 *
 * @property AdAccount $record
 */
class EditAdAccount extends EditRecord
{
    protected static string $resource = AdAccountResource::class;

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
        $isApi = ($data['source'] ?? null) === AdDataSource::MetaApi || ($data['source'] ?? null) === AdDataSource::MetaApi->value;

        if ($isApi && ! MetaConnection::query()->whereKey($data['meta_connection_id'] ?? null)->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['data.meta_connection_id' => 'Choose an active Meta Business token.']);
        }

        if (filled($data['external_id'] ?? null) && AdAccount::query()->where('platform', $this->record->platform)->where('external_id', $data['external_id'])->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.external_id' => 'This ad account is already set up.']);
        }

        return [
            ...Arr::only($data, ['name', 'external_id', 'currency', 'source', 'is_active']),
            'meta_connection_id' => $isApi ? $data['meta_connection_id'] : null,
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
