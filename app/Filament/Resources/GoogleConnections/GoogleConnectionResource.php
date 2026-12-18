<?php

namespace App\Filament\Resources\GoogleConnections;

use App\Filament\Resources\GoogleConnections\Pages\ManageGoogleConnections;
use App\Filament\Resources\Publications\PublicationResource;
use App\Filament\Support\DomainRules;
use App\Models\GoogleConnection;
use App\Services\Google\GoogleConnections;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Google accounts connected through Google's consent screen, used to send
 * Google Ads conversions, read Google Ads spend and import Google Analytics
 * and Search Console figures. Tokens are never shown; an account Google stopped accepting is
 * marked and must be connected again.
 */
class GoogleConnectionResource extends Resource
{
    protected static ?string $model = GoogleConnection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationLabel = 'Google accounts';

    protected static ?string $modelLabel = 'Google account';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('connectedBy'))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('google_email')->label('Google account'),
                TextColumn::make('scopes')->label('Access')
                    ->state(fn (GoogleConnection $record): string => implode(', ', $record->uses()) ?: 'None FLI uses'),
                TextColumn::make('connectedBy.name')->label('Connected by')->placeholder('—'),
                TextColumn::make('checked_at')->label('Last checked')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—')
                    ->description(fn (GoogleConnection $record): ?string => $record->last_error),
                IconColumn::make('is_active')->label('Connected')->boolean(),
            ])
            ->recordActions([
                Action::make('check')
                    ->label('Check')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (GoogleConnection $record): bool => $record->is_active)
                    ->action(function (GoogleConnection $record): void {
                        $problem = app(GoogleConnections::class)->check($record);

                        $problem === null
                            ? Notification::make()->title('Google accepts '.$record->label())->success()->send()
                            : Notification::make()->title('Something needs fixing')->body($problem)->danger()->send();
                    }),
                Action::make('disconnect')
                    ->label('Disconnect')
                    ->icon(Heroicon::OutlinedLinkSlash)
                    ->color('danger')
                    ->authorize('update')
                    ->visible(fn (GoogleConnection $record): bool => $record->is_active)
                    ->requiresConfirmation()
                    ->modalDescription('FLI asks Google to forget its access and drops the tokens. Google Ads destinations and ad accounts using this account stop reporting and reading spend until it is connected again.')
                    ->action(function (GoogleConnection $record): void {
                        $confirmed = DomainRules::attempt(fn (): bool => app(GoogleConnections::class)->disconnect($record));

                        Notification::make()->title('Disconnected '.$record->label())
                            ->body($confirmed ? null : 'Google did not confirm; remove FLI under the account\'s third-party access at myaccount.google.com to be sure.')
                            ->success()->send();
                    }),
            ])
            ->emptyStateHeading('No Google accounts')
            ->emptyStateDescription('Connect the Google account that has access to your clients\' Google Ads, Analytics and Search Console, to report their lead progress as Google Ads conversions, read their Google Ads spend and import their website figures.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageGoogleConnections::route('/'),
        ];
    }
}
