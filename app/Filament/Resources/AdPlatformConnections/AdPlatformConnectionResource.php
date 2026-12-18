<?php

namespace App\Filament\Resources\AdPlatformConnections;

use App\Enums\AdPlatform;
use App\Filament\Resources\AdPlatformConnections\Pages\ManageAdPlatformConnections;
use App\Filament\Resources\Publications\PublicationResource;
use App\Models\AdPlatformConnection;
use App\Services\Ads\AdPlatformConnections;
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
 * LinkedIn members and Microsoft Advertising users connected through the
 * platform's consent screen, used to read the spend of the ad accounts
 * they can see. Tokens are
 * never shown; a user the platform stopped accepting is marked and must
 * be connected again.
 */
class AdPlatformConnectionResource extends Resource
{
    protected static ?string $model = AdPlatformConnection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'Ad platform accounts';

    protected static ?string $modelLabel = 'ad platform account';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('connectedBy'))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('platform')->label('Platform'),
                TextColumn::make('name')->label('Name'),
                TextColumn::make('access_token_expires_at')->label('Access until')
                    ->state(fn (AdPlatformConnection $record): ?string => $record->is_active && blank($record->refresh_token) ? $record->access_token_expires_at?->timezone(PublicationResource::timezone())->format('d M Y') : null)
                    ->placeholder(fn (AdPlatformConnection $record): string => $record->is_active ? 'Renewed by FLI' : '—'),
                TextColumn::make('connectedBy.name')->label('Connected by')->placeholder('—'),
                TextColumn::make('checked_at')->label('Last checked')->dateTime('d M Y, H:i', PublicationResource::timezone())->placeholder('—')
                    ->description(fn (AdPlatformConnection $record): ?string => $record->last_error),
                IconColumn::make('is_active')->label('Connected')->boolean(),
            ])
            ->recordActions([
                Action::make('check')
                    ->label('Check')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->color('gray')
                    ->authorize('update')
                    ->visible(fn (AdPlatformConnection $record): bool => $record->is_active)
                    ->action(function (AdPlatformConnection $record): void {
                        $problem = app(AdPlatformConnections::class)->check($record);

                        $problem === null
                            ? Notification::make()->title($record->platform->getLabel().' accepts '.$record->label())->success()->send()
                            : Notification::make()->title('Something needs fixing')->body($problem)->danger()->send();
                    }),
                Action::make('disconnect')
                    ->label('Disconnect')
                    ->icon(Heroicon::OutlinedLinkSlash)
                    ->color('danger')
                    ->authorize('update')
                    ->visible(fn (AdPlatformConnection $record): bool => $record->is_active)
                    ->requiresConfirmation()
                    ->modalDescription(fn (AdPlatformConnection $record): string => 'FLI drops its tokens. Ad accounts read through this user stop reading spend until it is connected again. '.match ($record->platform) {
                        AdPlatform::Microsoft => 'Microsoft offers no way for FLI to withdraw its access itself: the user can remove FLI from the apps with access to their Microsoft account (account.live.com/consent/Manage for a personal account, myapps.microsoft.com for a work account).',
                        default => 'LinkedIn offers no way for FLI to withdraw its access itself: the member can remove FLI in their LinkedIn settings, under data privacy and permitted services.',
                    })
                    ->action(function (AdPlatformConnection $record): void {
                        app(AdPlatformConnections::class)->disconnect($record);

                        Notification::make()->title('Disconnected '.$record->label())->success()->send();
                    }),
            ])
            ->emptyStateHeading('No ad platform accounts')
            ->emptyStateDescription('Connect a LinkedIn member with a role on your clients\' LinkedIn ad accounts (Viewer is enough), or a Microsoft Advertising user with access to their Microsoft Advertising accounts, to read their spend every day.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageAdPlatformConnections::route('/'),
        ];
    }
}
