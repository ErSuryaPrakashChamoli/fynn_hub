<?php

namespace App\Filament\Resources\WhatsAppNumbers;

use App\Enums\Feature;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Filament\Resources\Publications\PublicationResource;
use App\Filament\Resources\WhatsAppNumbers\Pages\ManageWhatsAppNumbers;
use App\Filament\Support\DomainRules;
use App\Models\User;
use App\Models\WhatsAppNumber;
use App\Services\Marketing\WhatsApp\WhatsAppNumbers;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Each client's WhatsApp Business number on Meta's Cloud API: connected
 * with its phone number ID, business account and an access token (checked
 * with Meta before it is saved, never shown again), with what Meta last
 * reported about its connection and quality rating.
 */
class WhatsAppNumberResource extends Resource
{
    protected static ?string $model = WhatsAppNumber::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleOvalLeftEllipsis;

    protected static string|UnitEnum|null $navigationGroup = 'Marketing';

    protected static ?int $navigationSort = 12;

    protected static ?string $navigationLabel = 'WhatsApp numbers';

    protected static ?string $modelLabel = 'WhatsApp number';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::MarketingAutomation) && parent::canAccess();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('workspace'))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('display_phone_number')->label('Number')->placeholder('—')
                    ->description(fn (WhatsAppNumber $record): ?string => $record->verified_name),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('connection_status')->label('Meta reports')->badge()->placeholder('—')
                    ->color(fn (?string $state): string => strtoupper((string) $state) === 'CONNECTED' ? 'success' : 'warning'),
                TextColumn::make('quality_rating')->label('Quality')->badge()->placeholder('—')
                    ->color(fn (?string $state): string => match (strtoupper((string) $state)) {
                        'GREEN' => 'success',
                        'YELLOW' => 'warning',
                        'RED' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('checked_at')->label('Checked')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—')
                    ->description(fn (WhatsAppNumber $record): ?string => $record->last_error),
                IconColumn::make('is_active')->label('Sending')->boolean(),
                TextColumn::make('phone_number_id')->label('Phone number ID')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('business_account_id')->label('Business account ID')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                Action::make('check')
                    ->label('Check with WhatsApp')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->authorize('update')
                    ->action(function (WhatsAppNumber $record): void {
                        $checked = DomainRules::attempt(fn (): WhatsAppNumber => app(WhatsAppNumbers::class)->check($record), 'Not checked');

                        $checked->last_error === null
                            ? Notification::make()->title('Checked '.$checked->label())->body('Meta reports '.($checked->connection_status ?? 'no status').', quality '.($checked->quality_rating ?? 'unknown').'.')->success()->send()
                            : Notification::make()->title('Could not check '.$checked->label())->body($checked->last_error)->danger()->send();
                    }),
                Action::make('token')
                    ->label('New access token')
                    ->icon(Heroicon::OutlinedKey)
                    ->color('gray')
                    ->authorize('update')
                    ->modalDescription('The token is checked with WhatsApp before it replaces the current one.')
                    ->schema([
                        TextInput::make('access_token')->label('Access token')->password()->required()->maxLength(2000),
                    ])
                    ->action(function (WhatsAppNumber $record, array $data): void {
                        DomainRules::attempt(fn (): WhatsAppNumber => app(WhatsAppNumbers::class)->replaceToken($record, (string) $data['access_token'], self::user()));
                        Notification::make()->title('New token saved for '.$record->label())->success()->send();
                    }),
                Action::make('switchOff')
                    ->label('Switch off')
                    ->icon(Heroicon::OutlinedPause)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (WhatsAppNumber $record): bool => $record->is_active)
                    ->requiresConfirmation()
                    ->modalDescription('No more WhatsApp messages are sent from it. Delivery reports and replies for messages already sent are still recorded.')
                    ->action(function (WhatsAppNumber $record): void {
                        DomainRules::attempt(fn () => app(WhatsAppNumbers::class)->setActive($record, false));
                        Notification::make()->title('Switched off '.$record->label())->success()->send();
                    }),
                Action::make('switchOn')
                    ->label('Switch on')
                    ->icon(Heroicon::OutlinedPlay)
                    ->authorize('update')
                    ->visible(fn (WhatsAppNumber $record): bool => ! $record->is_active)
                    ->action(function (WhatsAppNumber $record): void {
                        DomainRules::attempt(fn () => app(WhatsAppNumbers::class)->setActive($record, true));
                        Notification::make()->title('Sending from '.$record->label())->success()->send();
                    }),
            ])
            ->emptyStateHeading('No WhatsApp numbers connected')
            ->emptyStateDescription('Connect a client\'s number from WhatsApp Manager to send it approved WhatsApp templates from campaigns and workflows.');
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
            'index' => ManageWhatsAppNumbers::route('/'),
        ];
    }
}
