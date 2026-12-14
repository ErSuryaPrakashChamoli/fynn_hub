<?php

namespace App\Filament\Resources\OutboundDeliveries;

use App\Enums\DeliveryStatus;
use App\Filament\Resources\OutboundDeliveries\Pages\ListOutboundDeliveries;
use App\Filament\Resources\OutboundDeliveries\Pages\ViewOutboundDelivery;
use App\Filament\Resources\OutboundDeliveries\Schemas\OutboundDeliveryInfolist;
use App\Filament\Resources\OutboundDeliveries\Tables\OutboundDeliveriesTable;
use App\Models\OutboundDelivery;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The outbox: every lead sent to the LMS and every status push to the
 * website, with its attempts.
 */
class OutboundDeliveryResource extends Resource
{
    protected static ?string $model = OutboundDelivery::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Deliveries';

    protected static ?string $recordTitleAttribute = 'uuid';

    public static function getNavigationBadge(): ?string
    {
        $failed = OutboundDelivery::query()->where('status', DeliveryStatus::Failed)->count();

        return $failed > 0 ? (string) $failed : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function infolist(Schema $schema): Schema
    {
        return OutboundDeliveryInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return OutboundDeliveriesTable::configure($table);
    }

    /**
     * @return Builder<OutboundDelivery>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('lead');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOutboundDeliveries::route('/'),
            'view' => ViewOutboundDelivery::route('/{record}'),
        ];
    }
}
