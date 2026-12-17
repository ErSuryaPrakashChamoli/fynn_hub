<?php

namespace App\Filament\Resources\Websites\Pages;

use App\Enums\Permission;
use App\Enums\SnippetInstallStatus;
use App\Filament\Pages\WebsiteAnalytics;
use App\Filament\Resources\Websites\WebsiteResource;
use App\Filament\Support\DomainRules;
use App\Jobs\ImportGoogleFigures;
use App\Models\GoogleConnection;
use App\Models\User;
use App\Models\Website;
use App\Services\Google\GoogleAnalyticsImport;
use App\Services\Website\SnippetInstallCheck;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * @property Website $record
 */
class ViewWebsite extends ViewRecord
{
    protected static string $resource = WebsiteResource::class;

    /**
     * The GA4 properties listed in this request, by Google account.
     *
     * @var array<int, array{properties: array<string, string>, error: ?string}>
     */
    private array $ga4Properties = [];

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
            // Choosing the Google account and property is for members who manage
            // integrations: the account may see other clients' properties, which
            // a member limited to some clients must not import or list.
            Action::make('googleAnalytics')
                ->label(fn (): string => $this->record->importsGoogleAnalytics() ? 'Google Analytics' : 'Connect Google Analytics')
                ->icon(Heroicon::OutlinedChartPie)
                ->color('gray')
                ->authorize(fn (): bool => Gate::allows('update', $this->record) && Gate::allows(Permission::ManageIntegrations->value))
                ->modalDescription('FLI reads the property\'s sessions, new users, page views, engaged sessions and key events every night, by day and channel, and shows them under Analytics. The last 30 days are read at once.')
                ->fillForm(fn (): array => [
                    'google_connection_id' => $this->record->google_connection_id,
                    'ga4_property_id' => $this->record->ga4_property_id,
                ])
                ->schema([
                    Select::make('google_connection_id')
                        ->label('Google account')
                        ->options(fn (): array => GoogleConnection::optionsFor(GoogleConnection::AnalyticsScope))
                        ->helperText('Connected under Integrations → Google accounts; it needs at least Viewer access to the property.')
                        ->required()
                        ->live(),
                    TextInput::make('ga4_property_id')
                        ->label('GA4 property ID')
                        ->required()
                        ->maxLength(40)
                        ->datalist(fn (Get $get): array => array_keys($this->ga4Properties($get)['properties']))
                        ->helperText(fn (Get $get): string => $this->ga4PropertiesHelp($get)),
                ])
                ->action(function (array $data): void {
                    DomainRules::attempt(fn (): Website => app(GoogleAnalyticsImport::class)->connect(
                        $this->record,
                        filled($data['google_connection_id'] ?? null) ? (int) $data['google_connection_id'] : null,
                        $data['ga4_property_id'] ?? null,
                    ));

                    Notification::make()->title('Google Analytics connected')->body('The last 30 days are being imported; then every night.')->success()->send();
                }),
            Action::make('importGoogleAnalytics')
                ->label('Import Google Analytics now')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => $this->record->importsGoogleAnalytics())
                ->requiresConfirmation()
                ->modalDescription('The last 30 days are read again from Google Analytics and replace what FLI holds for them.')
                ->action(function (): void {
                    ImportGoogleFigures::dispatch(ImportGoogleFigures::Analytics, $this->record->getKey(), 30);

                    Notification::make()->title('Importing Google Analytics')->body('The figures are updated in a few minutes.')->success()->send();
                }),
            Action::make('disconnectGoogleAnalytics')
                ->label('Stop importing Google Analytics')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('gray')
                ->authorize('update')
                ->visible(fn (): bool => $this->record->importsGoogleAnalytics())
                ->requiresConfirmation()
                ->modalDescription('FLI stops reading the property. Figures already imported stay.')
                ->action(function (): void {
                    app(GoogleAnalyticsImport::class)->disconnect($this->record);

                    Notification::make()->title('Google Analytics is no longer imported')->success()->send();
                }),
            EditAction::make(),
        ];
    }

    /**
     * The properties of the chosen account, or why they could not be listed.
     *
     * @return array{properties: array<string, string>, error: ?string}
     */
    private function ga4Properties(Get $get): array
    {
        $connectionId = (int) $get('google_connection_id');

        return $this->ga4Properties[$connectionId] ??= (function () use ($connectionId): array {
            $connection = $connectionId === 0 ? null : GoogleConnection::query()->find($connectionId);

            return $connection instanceof GoogleConnection && $connection->isUsable(GoogleConnection::AnalyticsScope)
                ? app(GoogleAnalyticsImport::class)->cachedProperties($connection)
                : ['properties' => [], 'error' => null];
        })();
    }

    private function ga4PropertiesHelp(Get $get): string
    {
        $found = $this->ga4Properties($get);

        return match (true) {
            $found['error'] !== null => $found['error'],
            $found['properties'] !== [] => 'The account can see: '.implode('; ', array_slice($found['properties'], 0, 8)).(count($found['properties']) > 8 ? '; and '.(count($found['properties']) - 8).' more.' : '.'),
            filled($get('google_connection_id')) => 'The account cannot see any GA4 property yet. In Google Analytics, Admin → Property settings shows the property ID.',
            default => 'In Google Analytics, Admin → Property settings shows the property ID.',
        };
    }
}
