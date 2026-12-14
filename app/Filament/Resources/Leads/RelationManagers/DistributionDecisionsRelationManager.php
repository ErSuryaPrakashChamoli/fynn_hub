<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Models\DistributionDecision;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;

/**
 * Every routing step for the lead: which policy version and strategy ran,
 * whom FLI asked for, with what chance, and what the LMS confirmed.
 */
class DistributionDecisionsRelationManager extends RelationManager
{
    protected static string $relationship = 'distributionDecisions';

    protected static ?string $title = 'Assignment';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['policy', 'policyVersion']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('attempt')->label('#'),
                TextColumn::make('policy.name')
                    ->label('Policy')
                    ->state(fn (DistributionDecision $record): string => $record->policy === null ? 'None (LMS rules)' : $record->policy->name.' v'.$record->policyVersion?->version),
                TextColumn::make('strategy')->badge(),
                TextColumn::make('outcome')->badge(),
                TextColumn::make('requested_employee_name')
                    ->label('Requested')
                    ->state(fn (DistributionDecision $record): ?string => $record->requested_employee_name ?? $record->requested_lms_employee_id)
                    ->placeholder('-'),
                TextColumn::make('probability')->label('Chance')->suffix('%')->placeholder('-'),
                TextColumn::make('confirmed_lms_employee_id')->label('Confirmed by LMS')->placeholder('-'),
                TextColumn::make('reason')->limit(60)->placeholder('-')->wrap(),
                TextColumn::make('decided_at')->label('Decided')->dateTime('d M Y, H:i:s'),
            ])
            ->recordActions([
                Action::make('candidates')
                    ->label('Candidates')
                    ->icon(Heroicon::OutlinedUsers)
                    ->color('gray')
                    ->visible(fn (DistributionDecision $record): bool => filled($record->candidates))
                    ->modalHeading('Employees considered')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (DistributionDecision $record): View => view('filament.resources.leads.decision-candidates', ['decision' => $record])),
            ]);
    }
}
