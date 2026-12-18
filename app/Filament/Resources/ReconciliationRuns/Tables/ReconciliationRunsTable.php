<?php

namespace App\Filament\Resources\ReconciliationRuns\Tables;

use App\Filament\Resources\ReconciliationRuns\Schemas\ReconciliationRunInfolist;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ReconciliationRunsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('started_at')->label('Started')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('workspace.name')->label('LMS of')->placeholder('The organization'),
                TextColumn::make('status')->badge()->color(fn (string $state): string => ReconciliationRunInfolist::statusColor($state)),
                TextColumn::make('checked')->numeric(),
                TextColumn::make('mismatches')->numeric(),
                TextColumn::make('updated')->numeric(),
                TextColumn::make('finished_at')->label('Finished')->dateTime('d M Y, H:i')->placeholder('-'),
                TextColumn::make('triggeredBy.name')->label('Started by')->placeholder('Schedule'),
                TextColumn::make('error')->limit(50)->placeholder('-')->toggleable(),
            ])
            ->defaultSort('started_at', 'desc')
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
