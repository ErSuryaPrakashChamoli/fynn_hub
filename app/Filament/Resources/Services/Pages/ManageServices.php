<?php

namespace App\Filament\Resources\Services\Pages;

use App\Enums\ServiceCategory;
use App\Filament\Resources\Services\ServiceResource;
use App\Models\Service;
use App\Services\Delivery\ServiceCatalogue;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageServices extends ManageRecords
{
    protected static string $resource = ServiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('installStandard')
                ->label('Add the standard services')
                ->icon(Heroicon::OutlinedSparkles)
                ->color('gray')
                ->authorize('create')
                ->visible(fn (): bool => Service::query()->count() < count(ServiceCategory::cases()))
                ->modalDescription('Adds one service per category (social media, SEO, paid ads…) with suggested monthly deliverables and no prices. Services you already have are kept.')
                ->requiresConfirmation()
                ->action(function (): void {
                    $added = app(ServiceCatalogue::class)->installStandard();
                    Notification::make()->title("{$added} services added")->success()->send();
                }),
            CreateAction::make(),
        ];
    }
}
