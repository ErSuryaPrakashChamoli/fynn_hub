<?php

namespace App\Filament\Resources\DistributionPolicies\Tables;

use App\Filament\Resources\DistributionPolicies\DistributionPolicyResource;
use App\Models\DistributionPolicy;
use App\Services\Distribution\PolicyResolver;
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
                TextColumn::make('overlaps')
                    ->label('Overlaps with')
                    ->state(fn (DistributionPolicy $record): array => app(PolicyResolver::class)->overlapping($record)->pluck('name')->all())
                    ->badge()
                    ->color('warning')
                    ->tooltip('Same priority and can take the same leads: the older policy is applied')
                    ->placeholder('-'),
                TextColumn::make('decisions_count')->label('Decisions')->counts('decisions'),
                TextColumn::make('updated_at')->label('Changed')->since(),
            ])
            ->recordActions([
                DistributionPolicyResource::simulateAction(),
                DistributionPolicyResource::replayAction(),
                EditAction::make(),
            ]);
    }
}
