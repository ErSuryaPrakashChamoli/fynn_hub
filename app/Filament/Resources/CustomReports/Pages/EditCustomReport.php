<?php

namespace App\Filament\Resources\CustomReports\Pages;

use App\Filament\Resources\CustomReports\CustomReportResource;
use App\Models\CustomReport;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property CustomReport $record
 */
class EditCustomReport extends EditRecord
{
    protected static string $resource = CustomReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (CustomReport::query()->where('name', trim((string) $data['name']))->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another custom report has this name.']);
        }

        return CustomReportResource::normalise($data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->record]);
    }
}
