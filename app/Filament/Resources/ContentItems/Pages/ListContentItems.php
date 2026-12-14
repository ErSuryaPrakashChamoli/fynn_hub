<?php

namespace App\Filament\Resources\ContentItems\Pages;

use App\Filament\Pages\ContentCalendar;
use App\Filament\Resources\ContentItems\ContentItemResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListContentItems extends ListRecords
{
    protected static string $resource = ContentItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('calendar')
                ->label('Calendar')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->url(fn (): string => ContentCalendar::getUrl())
                ->visible(fn (): bool => ContentCalendar::canAccess()),
            CreateAction::make(),
        ];
    }
}
