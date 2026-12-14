<?php

namespace App\Filament\Resources\DistributionPolicies\Tables;

use App\Filament\Resources\DistributionPolicies\DistributionPolicyResource;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class DistributionPoliciesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('priority')
            ->columns([
                TextColumn::make('priority')->sortable(),
                TextColumn::make('name')->searchable(),
                TextColumn::make('strategy')->badge(),
                TextColumn::make('fallback_strategy')->label('Fallback'),
                IconColumn::make('is_active')->label('Active')->boolean(),
                TextColumn::make('current_version')->label('Version')->prefix('v'),
                TextColumn::make('decisions_count')->label('Decisions')->counts('decisions'),
                TextColumn::make('updated_at')->label('Changed')->since(),
            ])
            ->recordActions([
                DistributionPolicyResource::simulateAction(),
                EditAction::make(),
            ]);
    }
}
