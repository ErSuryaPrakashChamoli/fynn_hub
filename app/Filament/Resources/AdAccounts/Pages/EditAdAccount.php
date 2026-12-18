<?php

namespace App\Filament\Resources\AdAccounts\Pages;

use App\Filament\Resources\AdAccounts\AdAccountResource;
use App\Models\AdAccount;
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
        $settings = AdAccountResource::sourceSettings($data, $this->record->platform);

        if ($settings['external_id'] !== null && AdAccount::query()->where('platform', $this->record->platform)->where('external_id', $settings['external_id'])->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.external_id' => 'This ad account is already set up.']);
        }

        return [
            ...Arr::only($data, ['name', 'currency', 'is_active']),
            ...$settings,
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
