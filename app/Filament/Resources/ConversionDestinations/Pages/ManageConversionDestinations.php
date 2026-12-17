<?php

namespace App\Filament\Resources\ConversionDestinations\Pages;

use App\Enums\ConversionPlatform;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ConversionDestinations\ConversionDestinationResource;
use App\Filament\Support\DomainRules;
use App\Models\ConversionDestination;
use App\Services\Conversions\ConversionDestinations;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

class ManageConversionDestinations extends ManageRecords
{
    protected static string $resource = ConversionDestinationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('connect')
                ->label('Connect a destination')
                ->icon(Heroicon::OutlinedPlus)
                ->authorize('create')
                ->modalDescription('GA4: the web data stream\'s measurement ID and a Measurement Protocol API secret created in that stream. Meta: the dataset (Pixel) ID and a Conversions API access token generated for it in Events Manager. Google Ads: the customer ID, a Google account connected under Integrations → Google accounts, and for each stage the ID of an "Import from clicks" conversion action. Only leads whose person agreed to sharing with ad platforms are reported; GA4 also needs the visitor\'s Google Analytics client ID from the website.')
                ->schema([
                    Select::make('workspace_id')
                        ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                        ->options(fn (): array => ClientRequestResource::workspaceOptions())
                        ->required(),
                    Select::make('platform')
                        ->options(ConversionPlatform::class)
                        ->required()
                        ->live()
                        ->afterStateUpdated(function (mixed $state, Set $set): void {
                            $platform = $state instanceof ConversionPlatform ? $state : ConversionPlatform::tryFrom((string) $state);
                            $set('stages', $platform?->defaultStages() ?? []);
                        }),
                    TextInput::make('account_id')
                        ->label(fn (Get $get): string => ConversionDestinationResource::platformOf($get)?->accountLabel() ?? 'Account')
                        ->required()
                        ->maxLength(40),
                    TextInput::make('secret')
                        ->label(fn (Get $get): string => ConversionDestinationResource::secretLabel(ConversionDestinationResource::platformOf($get)))
                        ->password()
                        ->required()
                        ->maxLength(2000)
                        ->visible(fn (Get $get): bool => ConversionDestinationResource::platformOf($get) !== ConversionPlatform::GoogleAds),
                    ...ConversionDestinationResource::googleAccountFields(fn (Get $get): bool => ConversionDestinationResource::platformOf($get) === ConversionPlatform::GoogleAds),
                    TextInput::make('test_event_code')
                        ->label('Test event code (optional)')
                        ->helperText('From Events Manager → Test events. Used only by "Send a test event".')
                        ->maxLength(40)
                        ->visible(fn (Get $get): bool => ConversionDestinationResource::platformOf($get) === ConversionPlatform::Meta),
                    ConversionDestinationResource::stagesFieldset(fn (Get $get): ?ConversionPlatform => ConversionDestinationResource::platformOf($get)),
                    Toggle::make('send_values')->label('Send approved and disbursed amounts')->helperText(ConversionDestinationResource::valuesHelp()),
                ])
                ->action(function (array $data): void {
                    $platform = $data['platform'] instanceof ConversionPlatform ? $data['platform'] : ConversionPlatform::from((string) $data['platform']);

                    $destination = DomainRules::attempt(fn (): ConversionDestination => app(ConversionDestinations::class)->connect(
                        (int) $data['workspace_id'],
                        $platform,
                        (string) $data['account_id'],
                        $data['secret'] ?? null,
                        (array) ($data['stages'] ?? []),
                        (bool) ($data['send_values'] ?? false),
                        $data['test_event_code'] ?? null,
                        ConversionDestinationResource::user(),
                        filled($data['google_connection_id'] ?? null) ? (int) $data['google_connection_id'] : null,
                        $data['login_account_id'] ?? null,
                    ));

                    Notification::make()->title('Connected '.$destination->label())->body('Use "'.ConversionDestinationResource::testLabel($platform).'" to check the setup.')->success()->send();
                }),
        ];
    }
}
