<?php

namespace App\Filament\Resources\ConversionDestinations;

use App\Enums\ConversionPlatform;
use App\Enums\ConversionStage;
use App\Enums\Feature;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\ConversionDestinations\Pages\ManageConversionDestinations;
use App\Filament\Resources\Publications\PublicationResource;
use App\Filament\Support\DomainRules;
use App\Models\ConversionDestination;
use App\Models\GoogleConnection;
use App\Models\User;
use App\Services\Conversions\ConversionDestinations;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Where each client's lead progress is reported as conversions: a GA4
 * property, a Meta dataset or a Google Ads account, the event (or Google
 * Ads conversion action) each stage is sent as, whether amounts go with
 * them, and how the last 30 days went, with what Google Ads made of the
 * conversions it took. Only people who agreed to sharing with ad platforms
 * are reported.
 */
class ConversionDestinationResource extends Resource
{
    protected static ?string $model = ConversionDestination::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowTrendingUp;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 13;

    protected static ?string $navigationLabel = 'Conversion destinations';

    protected static ?string $modelLabel = 'conversion destination';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::PaidAds) && parent::canAccess();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'googleConnection']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('platform')->badge(),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('account_id')->label('Account')
                    ->description(fn (ConversionDestination $record): ?string => $record->platform === ConversionPlatform::GoogleAds ? 'Through '.($record->googleConnection?->label() ?? 'no Google account') : null),
                TextColumn::make('stages')->label('Stages reported')
                    ->state(fn (ConversionDestination $record): string => self::stagesText($record))
                    ->wrap(),
                TextColumn::make('last_30_days')->label('Last 30 days')
                    ->state(function (ConversionDestination $record): string {
                        $summary = app(ConversionDestinations::class)->summary($record);

                        return "{$summary['sent']} sent · {$summary['waiting']} waiting · {$summary['not_sent']} not sent · {$summary['failed']} failed";
                    })
                    ->description(function (ConversionDestination $record): ?string {
                        $results = app(ConversionDestinations::class)->results($record);

                        return $results === null ? null : "Google: {$results['accepted']} accepted · {$results['refused']} refused · {$results['awaited']} awaited · {$results['not_known']} not known";
                    })
                    ->wrap(),
                TextColumn::make('checked_at')->label('Setup checked')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—')
                    ->description(fn (ConversionDestination $record): ?string => $record->last_error),
                IconColumn::make('is_active')->label('Reporting')->boolean(),
                IconColumn::make('send_values')->label('With amounts')->boolean()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                SelectFilter::make('platform')->options(ConversionPlatform::class),
            ])
            ->recordActions([
                Action::make('test')
                    ->label(fn (ConversionDestination $record): string => self::testLabel($record->platform))
                    ->icon(Heroicon::OutlinedBeaker)
                    ->color('gray')
                    ->authorize('update')
                    ->action(function (ConversionDestination $record): void {
                        $checked = DomainRules::attempt(fn (): ConversionDestination => app(ConversionDestinations::class)->test($record), 'Not checked');

                        $checked->last_error === null
                            ? Notification::make()->title('Nothing wrong found')->body(match ($checked->platform) {
                                ConversionPlatform::Meta => 'Meta received the test event; it shows in Events Manager → Test events.',
                                ConversionPlatform::GoogleAds => 'Google Ads accepted a check conversion without recording it.',
                                ConversionPlatform::Ga4 => 'Google Analytics accepted the events. It does not check the API secret: look for them in GA4 → Realtime after the next lead.',
                            })->success()->send()
                            : Notification::make()->title('Something needs fixing')->body($checked->last_error)->danger()->send();
                    }),
                Action::make('edit')
                    ->label('Stages')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->color('gray')
                    ->authorize('update')
                    ->fillForm(fn (ConversionDestination $record): array => [
                        'stages' => $record->stages,
                        'send_values' => $record->send_values,
                        'test_event_code' => $record->test_event_code,
                    ])
                    ->schema(fn (ConversionDestination $record): array => [
                        self::stagesFieldset(fn (): ConversionPlatform => $record->platform),
                        Toggle::make('send_values')->label('Send approved and disbursed amounts')->helperText(self::valuesHelp()),
                        TextInput::make('test_event_code')->label('Test event code')->maxLength(40)
                            ->helperText('From Events Manager → Test events. Used only by "Send a test event".')
                            ->visible($record->platform === ConversionPlatform::Meta),
                    ])
                    ->action(function (ConversionDestination $record, array $data): void {
                        DomainRules::attempt(fn (): ConversionDestination => app(ConversionDestinations::class)->update(
                            $record,
                            (array) ($data['stages'] ?? []),
                            (bool) ($data['send_values'] ?? false),
                            $data['test_event_code'] ?? null,
                        ));
                        Notification::make()->title('Saved '.$record->label())->success()->send();
                    }),
                Action::make('googleAccount')
                    ->label('Google account')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (ConversionDestination $record): bool => $record->platform === ConversionPlatform::GoogleAds)
                    ->fillForm(fn (ConversionDestination $record): array => [
                        'google_connection_id' => $record->google_connection_id,
                        'login_account_id' => $record->login_account_id,
                    ])
                    ->schema(self::googleAccountFields(fn (): bool => true))
                    ->action(function (ConversionDestination $record, array $data): void {
                        DomainRules::attempt(fn (): ConversionDestination => app(ConversionDestinations::class)->useGoogleAccount(
                            $record,
                            filled($data['google_connection_id'] ?? null) ? (int) $data['google_connection_id'] : null,
                            $data['login_account_id'] ?? null,
                        ));
                        Notification::make()->title('Saved '.$record->label())->success()->send();
                    }),
                Action::make('secret')
                    ->label(fn (ConversionDestination $record): string => $record->platform === ConversionPlatform::Meta ? 'New access token' : 'New API secret')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (ConversionDestination $record): bool => $record->platform !== ConversionPlatform::GoogleAds)
                    ->schema(fn (ConversionDestination $record): array => [
                        TextInput::make('secret')->label(self::secretLabel($record->platform))->password()->required()->maxLength(2000),
                    ])
                    ->action(function (ConversionDestination $record, array $data): void {
                        DomainRules::attempt(fn (): ConversionDestination => app(ConversionDestinations::class)->replaceSecret($record, (string) $data['secret']));
                        Notification::make()->title('New secret saved for '.$record->label())->success()->send();
                    }),
                Action::make('switchOff')
                    ->label('Switch off')
                    ->icon(Heroicon::OutlinedPause)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (ConversionDestination $record): bool => $record->is_active)
                    ->requiresConfirmation()
                    ->modalDescription('No more conversions are reported to it, and those still waiting are cancelled. Conversions already sent stay with the platform.')
                    ->action(function (ConversionDestination $record): void {
                        $cancelled = DomainRules::attempt(fn (): int => app(ConversionDestinations::class)->setActive($record, false));
                        Notification::make()->title('Switched off '.$record->label())->body($cancelled.' waiting conversion(s) cancelled.')->success()->send();
                    }),
                Action::make('switchOn')
                    ->label('Switch on')
                    ->icon(Heroicon::OutlinedPlay)
                    ->authorize('update')
                    ->visible(fn (ConversionDestination $record): bool => ! $record->is_active)
                    ->action(function (ConversionDestination $record): void {
                        DomainRules::attempt(fn (): int => app(ConversionDestinations::class)->setActive($record, true));
                        Notification::make()->title('Reporting to '.$record->label())->body('Stages reached from now on are reported.')->success()->send();
                    }),
            ])
            ->emptyStateHeading('No conversion destinations')
            ->emptyStateDescription('Connect a client\'s GA4 property, Meta dataset or Google Ads account to report which leads qualified, applied and were disbursed, so their ads learn from real outcomes.');
    }

    /**
     * One text field per stage, named as the platform receives it; for
     * Google Ads, the conversion action's ID.
     *
     * @param  callable(Get): ?ConversionPlatform  $platform
     */
    public static function stagesFieldset(callable $platform): Fieldset
    {
        return Fieldset::make(fn (Get $get): string => $platform($get) === ConversionPlatform::GoogleAds
            ? 'Conversion action ID for each stage (leave blank to not report a stage)'
            : 'Stages reported (leave blank to not report a stage)')
            ->schema(array_map(
                fn (ConversionStage $stage): TextInput => TextInput::make('stages.'.$stage->value)
                    ->label($stage->getLabel())
                    ->maxLength(50)
                    ->placeholder(fn (Get $get): string => $platform($get)?->defaultStages()[$stage->value] ?? 'Not reported'),
                ConversionStage::cases(),
            ))
            ->columns(3);
    }

    /**
     * The Google account a Google Ads destination sends through, and the
     * manager account to sign in through, if any.
     *
     * @param  callable(Get): bool  $visible
     * @return list<Select|TextInput>
     */
    public static function googleAccountFields(callable $visible): array
    {
        return [
            Select::make('google_connection_id')
                ->label('Google account')
                ->options(fn (): array => GoogleConnection::optionsFor(GoogleConnection::DataManagerScope))
                ->helperText('Connected under Integrations → Google accounts; it needs access to the Google Ads account.')
                ->required(fn (Get $get): bool => $visible($get))
                ->visible(fn (Get $get): bool => $visible($get)),
            TextInput::make('login_account_id')
                ->label('Manager account ID (optional)')
                ->helperText('Only when the Google account reaches the client\'s account through a manager account.')
                ->maxLength(20)
                ->visible(fn (Get $get): bool => $visible($get)),
        ];
    }

    public static function testLabel(ConversionPlatform $platform): string
    {
        return match ($platform) {
            ConversionPlatform::Meta => 'Send a test event',
            ConversionPlatform::GoogleAds => 'Check with Google Ads',
            ConversionPlatform::Ga4 => 'Check the events',
        };
    }

    public static function secretLabel(?ConversionPlatform $platform): string
    {
        return $platform === ConversionPlatform::Meta ? 'Access token' : 'Measurement Protocol API secret';
    }

    public static function valuesHelp(): string
    {
        return 'Off by default: the amounts are the client\'s business figures. When on, the Approved and Disbursed stages carry the amounts the LMS reported, in rupees.';
    }

    public static function platformOf(Get $get): ?ConversionPlatform
    {
        $state = $get('platform');

        return $state instanceof ConversionPlatform ? $state : ConversionPlatform::tryFrom((string) $state);
    }

    public static function user(): User
    {
        $user = Filament::auth()->user();
        assert($user instanceof User);

        return $user;
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageConversionDestinations::route('/'),
        ];
    }

    private static function stagesText(ConversionDestination $record): string
    {
        $parts = [];

        foreach (ConversionStage::cases() as $stage) {
            $name = $record->eventFor($stage);

            if ($name !== null) {
                $parts[] = $stage->getLabel().' → '.$name;
            }
        }

        return implode(', ', $parts);
    }
}
