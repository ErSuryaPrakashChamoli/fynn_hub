<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Enums\ContentStage;
use App\Enums\Feature;
use App\Filament\Resources\ContentItems\ContentItemResource;
use App\Models\ContentItem;
use App\Services\Platform\Entitlements;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The client's content; each opens in the content studio.
 */
class ContentItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'contentItems';

    protected static ?string $title = 'Content';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return app(Entitlements::class)->allows(Feature::ContentStudio) && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('assignee'))
            ->defaultSort('planned_publish_on')
            ->recordUrl(fn (ContentItem $record): string => ContentItemResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('title')->wrap()->description(fn (ContentItem $record): string => $record->format->getLabel()),
                TextColumn::make('stage')->badge(),
                TextColumn::make('planned_publish_on')->label('Publication')->date('d M Y')->placeholder('—'),
                TextColumn::make('assignee.name')->label('Produced by')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('stage')->options(ContentStage::class)->multiple()->default(array_map(fn (ContentStage $stage): string => $stage->value, ContentStage::active())),
            ]);
    }
}
