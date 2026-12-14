<?php

namespace App\Filament\Resources\IntegrationConnections;

use App\Enums\IntegrationProvider;
use App\Enums\IntegrationType;
use App\Filament\Resources\IntegrationConnections\Pages\ManageIntegrationConnections;
use App\Filament\Support\DomainRules;
use App\Models\IntegrationConnection;
use App\Rules\SafeOutboundUrl;
use App\Services\Lms\LmsClient;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The organization's own LMS/CRM and website connections. Secrets are
 * write-only: they are stored encrypted and never shown again.
 */
class IntegrationConnectionResource extends Resource
{
    protected static ?string $model = IntegrationConnection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Connections';

    protected static ?string $modelLabel = 'connection';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('type')
                    ->options(fn (): array => collect(self::allowedTypes())->mapWithKeys(fn (IntegrationType $type): array => [$type->value => $type->getLabel()])->all())
                    ->required()
                    ->live()
                    ->disabledOn('edit')
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => $rule->where('organization_id', TenantContext::id()))
                    ->validationMessages(['unique' => 'This organization already has a connection of this type. Edit it instead.'])
                    ->helperText('Only the integrations your plan includes are listed.'),
                Select::make('provider')
                    ->options(fn (Get $get): array => collect(self::providersFor($get('type')))->mapWithKeys(fn (IntegrationProvider $provider): array => [$provider->value => $provider->getLabel()])->all())
                    ->required()
                    ->live(),
                TextInput::make('name')
                    ->required()
                    ->maxLength(255)
                    ->helperText('For example "Production LMS".'),
                TextInput::make('base_url')
                    ->label(fn (Get $get): string => self::typeOf($get('type')) === IntegrationType::Website ? 'Status endpoint URL' : 'API base URL')
                    ->url()
                    ->maxLength(255)
                    ->rule(new SafeOutboundUrl)
                    ->required(fn (Get $get): bool => ! self::isSimulated($get('provider')))
                    ->hidden(fn (Get $get): bool => self::isSimulated($get('provider'))),
                TextInput::make('api_key')
                    ->label('API key')
                    ->password()
                    ->maxLength(500)
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->formatStateUsing(fn (): ?string => null)
                    ->required(fn (Get $get, ?IntegrationConnection $record): bool => ! self::isSimulated($get('provider')) && $record?->credential('api_key') === null)
                    ->hidden(fn (Get $get): bool => self::isSimulated($get('provider')))
                    ->helperText(fn (string $operation): string => $operation === 'edit' ? 'Stored encrypted and never shown. Leave blank to keep the current key.' : 'Stored encrypted and never shown again.'),
                TextInput::make('signing_secret')
                    ->label('Signing secret')
                    ->password()
                    ->maxLength(500)
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->formatStateUsing(fn (): ?string => null)
                    ->required(fn (Get $get, ?IntegrationConnection $record): bool => ! self::isSimulated($get('provider')) && $record?->credential('signing_secret') === null)
                    ->hidden(fn (Get $get): bool => self::isSimulated($get('provider')))
                    ->helperText('Used to sign every request (HMAC-SHA256).'),
                TextInput::make('settings.timeout')
                    ->label('Timeout (seconds)')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(60)
                    ->placeholder('Default')
                    ->hidden(fn (Get $get): bool => self::isSimulated($get('provider'))),
                Toggle::make('settings.assignment_api')
                    ->label('LMS offers the assignment API')
                    ->helperText('Switch on only when the LMS lists eligible employees and accepts assignment requests (contract L6–L7). While off, the LMS assigns every lead by its own rules.')
                    ->visible(fn (Get $get): bool => self::typeOf($get('type')) === IntegrationType::Lms && ! self::isSimulated($get('provider'))),
                Toggle::make('is_enabled')
                    ->label('Enabled')
                    ->default(true)
                    ->helperText('While off, leads for this system wait as pending.'),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                TextColumn::make('type')->badge(),
                TextColumn::make('name')->searchable(),
                TextColumn::make('provider'),
                TextColumn::make('base_url')
                    ->label('Host')
                    ->formatStateUsing(fn (?string $state): ?string => $state === null ? null : parse_url($state, PHP_URL_HOST))
                    ->placeholder('—'),
                IconColumn::make('is_enabled')->label('Enabled')->boolean(),
                TextColumn::make('last_status')->label('Last test')->badge()->placeholder('Not tested')
                    ->color(fn (?string $state): string => match ($state) {
                        'ok' => 'success',
                        'failed' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('last_checked_at')->label('Tested')->since()->placeholder('Never'),
            ])
            ->recordActions([
                Action::make('test')
                    ->label('Test')
                    ->icon(Heroicon::OutlinedSignal)
                    ->visible(fn (IntegrationConnection $record): bool => $record->type === IntegrationType::Lms)
                    ->authorize('update')
                    ->action(fn (IntegrationConnection $record) => self::test($record)),
                EditAction::make()
                    ->mutateDataUsing(fn (array $data, IntegrationConnection $record): array => DomainRules::attempt(fn (): array => self::prepareForSave($data, $record))),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageIntegrationConnections::route('/'),
        ];
    }

    /**
     * Folds the write-only secret fields into the encrypted credentials,
     * keeping each stored secret that was left blank, and re-checks the plan
     * server-side.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function prepareForSave(array $data, ?IntegrationConnection $record): array
    {
        $type = $record?->type ?? self::typeOf($data['type'] ?? null);

        if ($type === null || ! in_array($type, self::allowedTypes(), true)) {
            throw ValidationException::withMessages(['type' => 'Your plan does not include this integration.']);
        }

        $provider = $data['provider'] instanceof IntegrationProvider ? $data['provider'] : IntegrationProvider::tryFrom((string) ($data['provider'] ?? ''));

        if ($provider === null || ! in_array($provider, self::providersFor($type), true)) {
            throw ValidationException::withMessages(['provider' => 'Choose a provider for this integration.']);
        }

        if ($provider->isSimulated()) {
            $data['base_url'] = null;
            $data['credentials'] = null;
        } else {
            $data['credentials'] = array_filter([
                'api_key' => filled($data['api_key'] ?? null) ? $data['api_key'] : $record?->credential('api_key'),
                'signing_secret' => filled($data['signing_secret'] ?? null) ? $data['signing_secret'] : $record?->credential('signing_secret'),
            ], filled(...));
        }

        if (blank($data['settings']['timeout'] ?? null)) {
            $data['settings'] = Arr::except($data['settings'] ?? [], 'timeout') ?: null;
        }

        $data['last_status'] = null;
        $data['last_error'] = null;

        return Arr::except($data, ['api_key', 'signing_secret']);
    }

    /**
     * Integration types the organization's plan includes.
     *
     * @return list<IntegrationType>
     */
    public static function allowedTypes(): array
    {
        $entitlements = app(Entitlements::class);

        return array_values(array_filter(IntegrationType::cases(), fn (IntegrationType $type): bool => $entitlements->allows($type->feature())));
    }

    /**
     * @return list<IntegrationProvider>
     */
    private static function providersFor(mixed $type): array
    {
        $type = self::typeOf($type);

        if ($type === null) {
            return [];
        }

        return array_values(array_filter($type->providers(), fn (IntegrationProvider $provider): bool => ! ($provider->isSimulated() && app()->isProduction())));
    }

    private static function typeOf(mixed $type): ?IntegrationType
    {
        return $type instanceof IntegrationType ? $type : IntegrationType::tryFrom((string) $type);
    }

    private static function isSimulated(mixed $provider): bool
    {
        $provider = $provider instanceof IntegrationProvider ? $provider : IntegrationProvider::tryFrom((string) $provider);

        return $provider?->isSimulated() === true;
    }

    /**
     * Calls the LMS health endpoint through this organization's connection
     * and records the outcome on the connection.
     */
    private static function test(IntegrationConnection $record): void
    {
        if (! $record->isUsable()) {
            Notification::make()->title('Enable and complete the connection first')->warning()->send();

            return;
        }

        $response = app(LmsClient::class)->health();

        $record->forceFill([
            'last_status' => $response->successful() ? 'ok' : 'failed',
            'last_checked_at' => now(),
            'last_error' => $response->successful() ? null : $response->error,
        ])->save();

        $response->successful()
            ? Notification::make()->title('The LMS answered')->body('Health check passed in '.$response->durationMs.' ms.')->success()->send()
            : Notification::make()->title('The LMS did not answer correctly')->body((string) $response->error)->danger()->persistent()->send();
    }
}
