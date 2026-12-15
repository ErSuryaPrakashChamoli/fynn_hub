<?php

namespace App\Filament\Resources\Websites\Pages;

use App\Filament\Pages\WebsiteAnalytics;
use App\Filament\Resources\Websites\WebsiteResource;
use App\Models\Website;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

/**
 * @property Website $record
 */
class ViewWebsite extends ViewRecord
{
    protected static string $resource = WebsiteResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('analytics')
                ->label('Analytics')
                ->icon(Heroicon::OutlinedChartBar)
                ->url(fn (): string => WebsiteAnalytics::getUrl(['website' => $this->record->getKey()])),
            Action::make('rotateKey')
                ->label('New site key')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->authorize('update')
                ->requiresConfirmation()
                ->modalDescription('Use this if another site is sending events with this site\'s key. The old tag stops working at once: replace it on every page of the website.')
                ->action(function (): void {
                    $this->record->forceFill(['site_key' => Website::newSiteKey()])->save();

                    Notification::make()->title('New site key created')->body('Replace the tag on the website.')->success()->send();
                }),
            EditAction::make(),
        ];
    }
}
