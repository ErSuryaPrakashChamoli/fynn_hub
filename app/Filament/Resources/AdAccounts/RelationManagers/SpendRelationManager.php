<?php

namespace App\Filament\Resources\AdAccounts\RelationManagers;

use App\Models\AdSpendSnapshot;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The account's daily campaign figures, with where each came from.
 */
class SpendRelationManager extends RelationManager
{
    protected static string $relationship = 'snapshots';

    protected static ?string $title = 'Daily spend';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('date')->date('d M Y')->sortable(),
                TextColumn::make('campaign_name')->label('Campaign')->description(fn (AdSpendSnapshot $record): ?string => $record->campaign_id)->searchable(['campaign_name', 'campaign_id'])->wrap(),
                TextColumn::make('spend')->numeric(2)->prefix(fn (AdSpendSnapshot $record): string => $record->currency.' ')->sortable(),
                TextColumn::make('impressions')->numeric(),
                TextColumn::make('clicks')->numeric(),
                TextColumn::make('reported_leads')->label('Leads (platform)')->numeric(),
                TextColumn::make('source')->label('From')->description(fn (AdSpendSnapshot $record): string => $record->fetched_at->format('d M Y, H:i')),
            ]);
    }
}
