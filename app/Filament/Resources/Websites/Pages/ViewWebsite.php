<?php

namespace App\Filament\Resources\Websites\Pages;

use App\Enums\SnippetInstallStatus;
use App\Filament\Pages\WebsiteAnalytics;
use App\Filament\Resources\Websites\WebsiteResource;
use App\Models\User;
use App\Models\Website;
use App\Services\Website\SnippetInstallCheck;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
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
            Action::make('checkInstall')
                ->label('Check installation')
                ->icon(Heroicon::OutlinedSignal)
                ->color('gray')
                ->authorize('update')
                ->modalDescription('FLI opens one page of the website and looks for this website\'s tag in its HTML.')
                ->schema([
                    TextInput::make('path')->label('Page')->prefix(fn (): string => 'https://'.$this->record->domain.'/')->placeholder('home page')->maxLength(300),
                ])
                ->action(function (array $data): void {
                    /** @var User $actor */
                    $actor = Filament::auth()->user();
                    $status = app(SnippetInstallCheck::class)->check($this->record, $actor, $data['path'] ?? null);
                    $this->record->refresh();

                    Notification::make()
                        ->title('Snippet: '.$status->getLabel())
                        ->body($this->record->install_detail)
                        ->color($status->getColor())
                        ->status($status === SnippetInstallStatus::Installed ? 'success' : 'warning')
                        ->send();
                }),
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
