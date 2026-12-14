<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Every time the lead was submitted, by any source. Raw payloads hold
 * personal data and are not shown here.
 */
class SubmissionsRelationManager extends RelationManager
{
    protected static string $relationship = 'submissions';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('source'))
            ->columns([
                TextColumn::make('received_at')->label('Received')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('source.name')->label('Source'),
                TextColumn::make('event')->badge()->color('gray'),
                TextColumn::make('form_type')->label('Form type')->placeholder('-'),
                TextColumn::make('form_name')->label('Form')->placeholder('-')->limit(40),
                TextColumn::make('external_id')->label('External ID')->placeholder('-')->copyable(),
                IconColumn::make('is_duplicate')->label('Repeat')->boolean(),
            ])
            ->defaultSort('received_at', 'desc');
    }
}
