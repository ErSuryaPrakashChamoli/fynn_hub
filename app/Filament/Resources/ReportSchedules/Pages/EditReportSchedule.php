<?php

namespace App\Filament\Resources\ReportSchedules\Pages;

use App\Filament\Resources\ReportSchedules\ReportScheduleResource;
use App\Models\ReportSchedule;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property ReportSchedule $record
 */
class EditReportSchedule extends EditRecord
{
    protected static string $resource = ReportScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (ReportSchedule::query()->where('name', $data['name'])->whereKeyNot($this->record->getKey())->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another scheduled report has this name.']);
        }

        return ReportScheduleResource::normalise($data);
    }

    protected function afterSave(): void
    {
        ReportScheduleResource::reschedule($this->record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
