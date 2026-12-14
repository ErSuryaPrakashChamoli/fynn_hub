<?php

namespace App\Filament\Resources\AssetCollections;

use App\Enums\Feature;
use App\Filament\Resources\AssetCollections\Pages\ManageAssetCollections;
use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\AssetCollection;
use App\Services\Platform\Entitlements;
use App\Support\Tenancy\TenantContext;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

/**
 * Named groups of a client's assets. Deleting a collection keeps its
 * assets.
 */
class AssetCollectionResource extends Resource
{
    protected static ?string $model = AssetCollection::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Content';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Collections';

    protected static ?string $modelLabel = 'collection';

    public static function canAccess(): bool
    {
        return app(Entitlements::class)->allows(Feature::ContentStudio) && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions())
                    ->required()
                    ->in(fn (): array => array_keys(ClientRequestResource::workspaceOptions()))
                    ->disabledOn('edit'),
                TextInput::make('name')
                    ->required()
                    ->maxLength(150)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get, ?AssetCollection $record) => $rule->where('workspace_id', $record?->workspace_id ?? $get('workspace_id'))),
                Textarea::make('description')->rows(2)->maxLength(2000)->columnSpanFull(),
            ])
            ->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('workspace')->withCount('assets'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->description(fn (AssetCollection $record): ?string => $record->description),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                TextColumn::make('assets_count')
                    ->label('Assets')
                    ->url(fn (AssetCollection $record): string => AssetResource::getUrl('index').'?'.http_build_query(['filters' => ['collections' => ['values' => [$record->getKey()]]]])),
            ])
            ->filters([
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()->modalDescription('The assets stay in the library.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageAssetCollections::route('/'),
        ];
    }
}
