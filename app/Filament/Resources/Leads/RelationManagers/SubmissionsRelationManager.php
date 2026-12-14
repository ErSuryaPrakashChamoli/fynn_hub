<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Models\LeadSubmission;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Every time the lead was submitted, by any source: its touchpoints, used by
 * the attribution report. Raw payloads hold personal data and are not shown
 * here.
 */
class SubmissionsRelationManager extends RelationManager
{
    protected static string $relationship = 'submissions';

    protected static ?string $title = 'Submissions and touchpoints';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['source', 'attribution']))
            ->columns([
                TextColumn::make('received_at')->label('Received')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('source.name')->label('Source'),
                TextColumn::make('event')->badge()->color('gray'),
                TextColumn::make('form_type')->label('Form type')->placeholder('-'),
                TextColumn::make('form_name')->label('Form')->placeholder('-')->limit(40),
                TextColumn::make('campaign')
                    ->label('Campaign')
                    ->state(fn (LeadSubmission $record): ?string => $record->attribution?->utm_campaign ?? $record->attribution?->campaign_name)
                    ->placeholder('-')
                    ->limit(40),
                TextColumn::make('source_medium')
                    ->label('UTM source / medium')
                    ->state(fn (LeadSubmission $record): ?string => $record->attribution === null || ($record->attribution->utm_source === null && $record->attribution->utm_medium === null)
                        ? $record->attribution?->platform
                        : ($record->attribution->utm_source ?? '(none)').' / '.($record->attribution->utm_medium ?? '(none)'))
                    ->placeholder('-')
                    ->toggleable(),
                TextColumn::make('external_id')->label('External ID')->placeholder('-')->copyable()->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_duplicate')->label('Repeat')->boolean(),
            ])
            ->defaultSort('received_at', 'desc');
    }
}
