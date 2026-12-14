<?php

namespace App\Filament\Resources\Workspaces\RelationManagers;

use App\Enums\RequestStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\ClientRequest;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The client's requests; each opens in the request desk.
 */
class RequestsRelationManager extends RelationManager
{
    protected static string $relationship = 'requests';

    protected static ?string $title = 'Requests';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('subject')
            ->modifyQueryUsing(fn (Builder $query) => $query->with('assignee'))
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (ClientRequest $record): string => ClientRequestResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('id')->label('Ref')->formatStateUsing(fn (ClientRequest $record): string => $record->reference()),
                TextColumn::make('subject')->wrap(),
                TextColumn::make('priority')->badge(),
                TextColumn::make('status')->badge(),
                IconColumn::make('escalated_at')->label('Escalated')->boolean()->state(fn (ClientRequest $record): bool => $record->escalated_at !== null),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('—'),
                TextColumn::make('due_at')->label('Due')->since()->color(fn (ClientRequest $record): ?string => $record->isOverdue() ? 'danger' : null),
            ])
            ->filters([
                SelectFilter::make('status')->options(RequestStatus::class)->multiple()->default(array_map(fn (RequestStatus $status): string => $status->value, RequestStatus::open())),
            ]);
    }
}
