<?php

namespace App\Filament\Resources\AdSpendImports\Pages;

use App\Filament\Resources\AdSpendImports\AdSpendImportResource;
use App\Filament\Support\DomainRules;
use App\Models\AdAccount;
use App\Models\User;
use App\Services\Ads\AdSpendImportManager;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateAdSpendImport extends CreateRecord
{
    protected static string $resource = AdSpendImportResource::class;

    protected static ?string $title = 'Import spend';

    protected static bool $canCreateAnother = false;

    /**
     * The upload is checked and its headers read; the columns are mapped
     * on the next page.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $user */
        $user = Filament::auth()->user();
        $account = AdAccount::query()->whereKey($data['ad_account_id'])->where('is_active', true)->firstOrFail();

        return DomainRules::attempt(fn (): Model => app(AdSpendImportManager::class)->prepare(
            (string) $data['file_path'],
            (string) ($data['file_name'] ?? basename((string) $data['file_path'])),
            $account,
            $user,
        ));
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'File uploaded. Check the columns and start the import.';
    }
}
