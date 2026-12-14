<?php

namespace App\Filament\Resources\MetaConnections;

use App\Filament\Resources\MetaConnections\Pages\CreateMetaConnection;
use App\Filament\Resources\MetaConnections\Pages\EditMetaConnection;
use App\Filament\Resources\MetaConnections\Pages\ListMetaConnections;
use App\Filament\Resources\MetaConnections\Pages\ViewMetaConnection;
use App\Filament\Resources\MetaConnections\RelationManagers\PagesRelationManager;
use App\Filament\Resources\MetaConnections\Schemas\MetaConnectionForm;
use App\Filament\Resources\MetaConnections\Schemas\MetaConnectionInfolist;
use App\Filament\Resources\MetaConnections\Tables\MetaConnectionsTable;
use App\Models\MetaConnection;
use BackedEnum;
use Closure;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Throwable;
use UnitEnum;

/**
 * Meta Business connections: a system-user (or user) access token that can
 * read the Pages and Lead Ads forms FynnHub ingests.
 */
class MetaConnectionResource extends Resource
{
    protected static ?string $model = MetaConnection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Meta connections';

    protected static ?string $modelLabel = 'Meta connection';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return MetaConnectionForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return MetaConnectionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MetaConnectionsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            PagesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMetaConnections::route('/'),
            'create' => CreateMetaConnection::route('/create'),
            'view' => ViewMetaConnection::route('/{record}'),
            'edit' => EditMetaConnection::route('/{record}/edit'),
        ];
    }

    /**
     * Runs a Graph API operation from the panel and reports the result.
     *
     * @param  Closure(): string  $operation  returns the success message
     */
    public static function attempt(Closure $operation): void
    {
        try {
            Notification::make()->title($operation())->success()->send();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()->title('Meta request failed')->body($exception->getMessage())->danger()->persistent()->send();
        }
    }
}
