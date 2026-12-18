<?php

namespace App\Filament\Resources\OutcomeImports\Pages;

use App\Filament\Resources\OutcomeImports\OutcomeImportResource;
use App\Filament\Support\DomainRules;
use App\Models\User;
use App\Services\Imports\OutcomeImportManager;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateOutcomeImport extends CreateRecord
{
    protected static string $resource = OutcomeImportResource::class;

    protected static ?string $title = 'Import sales outcomes';

    protected static bool $canCreateAnother = false;

    /**
     * The upload is checked (readable, not imported before) and its headers
     * read; the columns are mapped on the next page.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return DomainRules::attempt(fn (): Model => app(OutcomeImportManager::class)->prepare(
            (string) $data['file_path'],
            (string) ($data['file_name'] ?? basename((string) $data['file_path'])),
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
