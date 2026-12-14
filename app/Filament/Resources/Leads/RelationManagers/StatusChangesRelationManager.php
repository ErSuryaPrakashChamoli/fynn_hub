<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class StatusChangesRelationManager extends RelationManager
{
    protected static string $relationship = 'statusChanges';

    protected static ?string $title = 'Status history';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('user'))
            ->columns([
                TextColumn::make('occurred_at')->label('When')->dateTime('d M Y, H:i:s')->sortable(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('label')->wrap(),
                TextColumn::make('description')->wrap()->placeholder('-'),
                TextColumn::make('user.name')->label('By')->placeholder('System'),
            ])
            ->defaultSort(fn ($query) => $query->orderByDesc('occurred_at')->orderByDesc('id'))
            ->paginated([25, 50]);
    }
}
