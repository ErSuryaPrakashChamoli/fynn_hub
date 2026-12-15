<?php

namespace App\Filament\Resources\ReportSchedules\Pages;

use App\Filament\Resources\ReportSchedules\ReportScheduleResource;
use App\Models\ReportSchedule;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Validation\ValidationException;

/**
 * @property ReportSchedule $record
 */
class CreateReportSchedule extends CreateRecord
{
    protected static string $resource = ReportScheduleResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (ReportSchedule::query()->where('name', $data['name'])->exists()) {
            throw ValidationException::withMessages(['data.name' => 'Another scheduled report has this name.']);
        }

        return [...ReportScheduleResource::normalise($data), 'created_by_user_id' => Filament::auth()->id()];
    }

    protected function afterCreate(): void
    {
        ReportScheduleResource::reschedule($this->record);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
