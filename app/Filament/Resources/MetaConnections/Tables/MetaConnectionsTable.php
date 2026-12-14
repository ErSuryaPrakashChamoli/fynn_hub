<?php

namespace App\Filament\Resources\MetaConnections\Tables;

use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class MetaConnectionsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('pages'))
            ->columns([
                TextColumn::make('name')->searchable(),
                TextColumn::make('status')->label('Token')->badge(),
                TextColumn::make('token_expires_at')->label('Expires')->date()->placeholder('Never'),
                TextColumn::make('pages_count')->label('Pages')->numeric(),
                IconColumn::make('is_active')->label('Active')->boolean(),
                TextColumn::make('last_checked_at')->label('Checked')->since()->placeholder('Never'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
