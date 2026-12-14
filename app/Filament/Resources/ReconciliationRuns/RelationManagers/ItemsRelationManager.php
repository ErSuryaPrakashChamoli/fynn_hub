<?php

namespace App\Filament\Resources\ReconciliationRuns\RelationManagers;

use App\Models\ReconciliationItem;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Differences found';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('lead'))
            ->columns([
                TextColumn::make('lead.reference')->label('Lead')->placeholder('Unknown to FynnHub'),
                TextColumn::make('issue')->badge()->color('warning'),
                TextColumn::make('details')
                    ->state(fn (ReconciliationItem $record): string => collect($record->details ?? [])
                        ->map(fn (mixed $value, string $key): string => $key.': '.(is_scalar($value) || $value === null ? (string) $value : json_encode($value)))
                        ->implode('; '))
                    ->wrap(),
                TextColumn::make('created_at')->label('Found')->dateTime('d M Y, H:i'),
            ]);
    }
}
