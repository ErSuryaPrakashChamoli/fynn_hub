<?php

namespace App\Filament\Resources\MetaLeadForms\Tables;

use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class MetaLeadFormsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->wrap(),
                TextColumn::make('page.name')->label('Page'),
                TextColumn::make('status')->badge()->color('gray')->placeholder('-'),
                TextColumn::make('product.name')->label('Product')->placeholder('From answers'),
                IconColumn::make('is_active')->label('Ingesting')->boolean(),
                TextColumn::make('last_lead_at')->label('Last lead')->since()->sortable()->placeholder('Never'),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('meta_page_id')->label('Page')->relationship('page', 'name'),
                TernaryFilter::make('is_active')->label('Ingesting'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
