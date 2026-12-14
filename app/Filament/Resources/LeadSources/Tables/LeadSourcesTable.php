<?php

namespace App\Filament\Resources\LeadSources\Tables;

use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LeadSourcesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('leads'))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('code')->fontFamily('mono')->toggleable(),
                TextColumn::make('channel')->badge(),
                IconColumn::make('is_active')->label('Active')->boolean(),
                IconColumn::make('distribute_to_lms')->label('To LMS')->boolean(),
                TextColumn::make('leads_count')->label('Leads')->numeric()->sortable(),
                TextColumn::make('last_lead_at')->label('Last lead')->since()->sortable()->placeholder('Never'),
            ])
            ->defaultSort('name')
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
