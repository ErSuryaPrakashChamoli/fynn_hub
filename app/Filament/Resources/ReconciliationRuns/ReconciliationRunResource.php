<?php

namespace App\Filament\Resources\ReconciliationRuns;

use App\Filament\Resources\ReconciliationRuns\Pages\ListReconciliationRuns;
use App\Filament\Resources\ReconciliationRuns\Pages\ViewReconciliationRun;
use App\Filament\Resources\ReconciliationRuns\RelationManagers\ItemsRelationManager;
use App\Filament\Resources\ReconciliationRuns\Schemas\ReconciliationRunInfolist;
use App\Filament\Resources\ReconciliationRuns\Tables\ReconciliationRunsTable;
use App\Models\ReconciliationRun;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Runs that compare FynnHub's LMS view of each lead with the LMS itself.
 */
class ReconciliationRunResource extends Resource
{
    protected static ?string $model = ReconciliationRun::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsUpDown;

    protected static string|UnitEnum|null $navigationGroup = 'Monitoring';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Reconciliation';

    public static function infolist(Schema $schema): Schema
    {
        return ReconciliationRunInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ReconciliationRunsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            ItemsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReconciliationRuns::route('/'),
            'view' => ViewReconciliationRun::route('/{record}'),
        ];
    }
}
