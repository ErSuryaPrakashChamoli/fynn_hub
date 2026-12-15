<?php

namespace App\Filament\Resources\AudienceSegments\Pages;

use App\Filament\Resources\AudienceSegments\AudienceSegmentResource;
use App\Filament\Support\DomainRules;
use App\Models\AudienceSegment;
use App\Services\Marketing\AudienceResolver;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property AudienceSegment $record
 */
class EditAudienceSegment extends EditRecord
{
    protected static string $resource = AudienceSegmentResource::class;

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
        if (AudienceSegment::query()->where('workspace_id', $this->record->workspace_id)->where('name', $data['name'])->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another audience for this client has this name.']);
        }

        return [
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'rules' => DomainRules::attempt(fn (): array => AudienceResolver::check((array) ($data['rules'] ?? []))),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
