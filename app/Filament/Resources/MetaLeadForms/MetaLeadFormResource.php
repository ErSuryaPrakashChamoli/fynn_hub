<?php

namespace App\Filament\Resources\MetaLeadForms;

use App\Filament\Resources\MetaLeadForms\Pages\EditMetaLeadForm;
use App\Filament\Resources\MetaLeadForms\Pages\ListMetaLeadForms;
use App\Filament\Resources\MetaLeadForms\Pages\ViewMetaLeadForm;
use App\Filament\Resources\MetaLeadForms\Schemas\MetaLeadFormForm;
use App\Filament\Resources\MetaLeadForms\Schemas\MetaLeadFormInfolist;
use App\Filament\Resources\MetaLeadForms\Tables\MetaLeadFormsTable;
use App\Models\MetaLeadForm;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class MetaLeadFormResource extends Resource
{
    protected static ?string $model = MetaLeadForm::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'Integrations';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = 'Meta lead forms';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return MetaLeadFormForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return MetaLeadFormInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MetaLeadFormsTable::configure($table);
    }

    /**
     * @return Builder<MetaLeadForm>
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['page', 'product']);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMetaLeadForms::route('/'),
            'view' => ViewMetaLeadForm::route('/{record}'),
            'edit' => EditMetaLeadForm::route('/{record}/edit'),
        ];
    }
}
