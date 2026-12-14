<?php

namespace App\Filament\Resources\LeadImports\Pages;

use App\Filament\Resources\LeadImports\LeadImportResource;
use App\Filament\Support\DomainRules;
use App\Models\LeadSource;
use App\Models\User;
use App\Services\Imports\LeadImportManager;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateLeadImport extends CreateRecord
{
    protected static string $resource = LeadImportResource::class;

    protected static ?string $title = 'Import leads';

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
        $source = LeadSource::query()->whereKey($data['lead_source_id'])->whereIn('id', array_keys(LeadImportResource::importSources()))->firstOrFail();

        return DomainRules::attempt(fn (): Model => app(LeadImportManager::class)->prepare(
            (string) $data['file_path'],
            (string) ($data['file_name'] ?? basename((string) $data['file_path'])),
            $source,
            filled($data['workspace_id'] ?? null) ? (int) $data['workspace_id'] : null,
            $user,
        ));
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'File uploaded. Check the column mapping and start the import.';
    }
}
