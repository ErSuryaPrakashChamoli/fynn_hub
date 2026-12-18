<?php

namespace App\Filament\Resources\CustomReports\Pages;

use App\Filament\Resources\CustomReports\CustomReportResource;
use App\Models\CustomReport;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property CustomReport $record
 */
class CreateCustomReport extends CreateRecord
{
    protected static string $resource = CustomReportResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (CustomReport::query()->where('name', trim((string) $data['name']))->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another custom report has this name.']);
        }

        return [...CustomReportResource::normalise($data), 'created_by_user_id' => Filament::auth()->id()];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }
}
