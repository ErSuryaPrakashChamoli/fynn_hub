<?php

namespace App\Filament\Resources\LoanProducts\Tables;

use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LoanProductsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount(['leads', 'aliases']))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code')->fontFamily('mono'),
                TextColumn::make('lms_code')->label('LMS product')->placeholder('-'),
                TextColumn::make('aliases_count')->label('Aliases')->numeric(),
                TextColumn::make('leads_count')->label('Leads')->numeric()->sortable(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
