<?php

namespace App\Filament\Resources\Leads;

use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Filament\Resources\Leads\RelationManagers\ConsentRecordsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\DeliveriesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\DistributionDecisionsRelationManager;
use App\Filament\Resources\Leads\RelationManagers\StatusChangesRelationManager;
use App\Filament\Resources\Leads\RelationManagers\SubmissionsRelationManager;
use App\Filament\Resources\Leads\Schemas\LeadInfolist;
use App\Filament\Resources\Leads\Tables\LeadsTable;
use App\Models\Lead;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * The Central Lead Repository. Leads are read-only here: they change only
 * through intake and LMS events, so the panel never edits customer data.
 */
class LeadResource extends Resource
{
    protected static ?string $model = Lead::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Leads';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'reference';

    public static function infolist(Schema $schema): Schema
    {
        return LeadInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LeadsTable::configure($table);
    }

    /**
     * @return Builder<Lead>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['source', 'product', 'contact']);
    }

    /**
     * @return list<string>
     */
    public static function getGloballySearchableAttributes(): array
    {
        return ['reference', 'central_lead_id', 'website_lead_id', 'meta_lead_id', 'lms_record_id'];
    }

    /**
     * @return array<string, string|null>
     */
    public static function getGlobalSearchResultDetails(Model $record): array
    {
        /** @var Lead $record */
        return [
            'Customer' => $record->customer_name,
            'Source' => $record->source?->name,
            'Status' => $record->distribution_status?->getLabel(),
        ];
    }

    public static function getRelations(): array
    {
        return [
            StatusChangesRelationManager::class,
            SubmissionsRelationManager::class,
            DeliveriesRelationManager::class,
            DistributionDecisionsRelationManager::class,
            ConsentRecordsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLeads::route('/'),
            'view' => ViewLead::route('/{record}'),
        ];
    }
}
