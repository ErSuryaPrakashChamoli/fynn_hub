<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Enums\DeliverableStatus;
use App\Enums\Feature;
use App\Filament\Resources\Deliverables\Actions\DeliverableActions;
use App\Filament\Resources\Deliverables\DeliverableResource;
use App\Filament\Support\Months;
use App\Models\Deliverable;
use App\Services\Platform\Entitlements;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The deliverables of a client or of one agreement, month by month. Each
 * opens in the deliverables desk; the workflow actions work here too.
 */
class DeliverablesRelationManager extends RelationManager
{
    protected static string $relationship = 'deliverables';

    protected static ?string $title = 'Deliverables';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return app(Entitlements::class)->allows(Feature::ServiceDelivery) && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['assignee', 'agreement']))
            ->defaultSort('due_on')
            ->recordUrl(fn (Deliverable $record): string => DeliverableResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('title')->wrap()->description(fn (Deliverable $record): string => $record->kind->getLabel()),
                TextColumn::make('status')->badge(),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('—'),
                TextColumn::make('due_on')
                    ->label('Due')
                    ->date('d M Y')
                    ->placeholder('—')
                    ->color(fn (Deliverable $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('revision_count')->label('Revisions')->numeric(),
            ])
            ->filters([
                SelectFilter::make('period')
                    ->label('Month')
                    ->options(fn (): array => Months::options())
                    ->default(now()->format('Y-m'))
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereDate('period_start', Months::parse($data['value'])->toDateString())
                        : $query),
                SelectFilter::make('status')->options(DeliverableStatus::class)->multiple(),
            ])
            ->recordActions([
                ActionGroup::make(DeliverableActions::all()),
            ]);
    }
}
