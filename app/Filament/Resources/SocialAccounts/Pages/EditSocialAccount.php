<?php

namespace App\Filament\Resources\SocialAccounts\Pages;

use App\Filament\Resources\SocialAccounts\SocialAccountResource;
use App\Models\SocialAccount;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;

/**
 * Only the name, handle and daily limit change; the platform, client and
 * Page are fixed once the account exists.
 *
 * @property SocialAccount $record
 */
class EditSocialAccount extends EditRecord
{
    protected static string $resource = SocialAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SocialAccountResource::checkAction(),
            SocialAccountResource::disableAction(),
            SocialAccountResource::enableAction(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return Arr::only($data, ['name', 'handle', 'daily_limit']);
    }
}
