<?php

namespace App\Filament\Resources\InboundMessages;

use App\Filament\Resources\InboundMessages\Pages\ListInboundMessages;
use App\Filament\Resources\InboundMessages\Pages\ViewInboundMessage;
use App\Filament\Resources\InboundMessages\Schemas\InboundMessageInfolist;
use App\Filament\Resources\InboundMessages\Tables\InboundMessagesTable;
use App\Models\InboundMessage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The inbox: every request and webhook FynnHub received, recorded before it
 * was processed.
 */
class InboundMessageResource extends Resource
{
    protected static ?string $model = InboundMessage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Inbox';

    protected static ?string $modelLabel = 'inbound message';

    protected static ?string $recordTitleAttribute = 'uuid';

    public static function infolist(Schema $schema): Schema
    {
        return InboundMessageInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return InboundMessagesTable::configure($table);
    }

    /**
     * @return Builder<InboundMessage>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['source', 'lead', 'apiClient']);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInboundMessages::route('/'),
            'view' => ViewInboundMessage::route('/{record}'),
        ];
    }
}
