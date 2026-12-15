<?php

namespace App\Filament\Resources\AudienceSegments\Pages;

use App\Filament\Resources\AudienceSegments\AudienceSegmentResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Support\DomainRules;
use App\Models\AudienceSegment;
use App\Services\Marketing\AudienceResolver;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property AudienceSegment $record
 */
class CreateAudienceSegment extends CreateRecord
{
    protected static string $resource = AudienceSegmentResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists((int) ($data['workspace_id'] ?? 0), ClientRequestResource::workspaceOptions())) {
            throw ValidationException::withMessages(['data.workspace_id' => 'Choose one of your clients.']);
        }

        if (AudienceSegment::query()->where('workspace_id', $data['workspace_id'])->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another audience for this client has this name.']);
        }

        return [
            'workspace_id' => $data['workspace_id'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'rules' => DomainRules::attempt(fn (): array => AudienceResolver::check((array) ($data['rules'] ?? []))),
            'created_by_user_id' => Filament::auth()->id(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
