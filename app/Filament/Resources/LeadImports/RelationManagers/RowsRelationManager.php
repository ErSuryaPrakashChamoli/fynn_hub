<?php

namespace App\Filament\Resources\LeadImports\RelationManagers;

use App\Enums\ImportRowStatus;
use App\Filament\Resources\Leads\LeadResource;
use App\Models\LeadImportRow;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * The result of every row. Row numbers are the spreadsheet's, header = 1.
 */
class RowsRelationManager extends RelationManager
{
    protected static string $relationship = 'rows';

    protected static ?string $title = 'Rows';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('lead'))
            ->defaultSort('row_number')
            ->poll(fn (): ?string => $this->getOwnerRecord()->status->isFinished() ? null : '5s')
            ->columns([
                TextColumn::make('row_number')->label('Row')->sortable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('lead.reference')
                    ->label('Lead')
                    ->placeholder('-')
                    ->url(fn (LeadImportRow $record): ?string => $record->lead === null ? null : LeadResource::getUrl('view', ['record' => $record->lead])),
                TextColumn::make('errors')
                    ->label('Problem')
                    ->state(fn (LeadImportRow $record): ?string => $record->errors === null ? null : implode(' ', $record->errors))
                    ->placeholder('-')
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('status')->options(ImportRowStatus::class)->multiple(),
            ]);
    }
}
