<?php

namespace App\Filament\Resources\Leads\RelationManagers;

use App\Models\ConsentRecord;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The customer's consent history, newest first, from this lead and their
 * other leads. Entries are added, never changed.
 */
class ConsentRecordsRelationManager extends RelationManager
{
    protected static string $relationship = 'contactConsentRecords';

    protected static ?string $title = 'Consent';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['recordedBy', 'lead']))
            ->defaultSort('captured_at', 'desc')
            ->columns([
                TextColumn::make('captured_at')->label('When')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('purpose')->badge()->color('gray'),
                TextColumn::make('channel'),
                TextColumn::make('status')->label('Answer')->badge(),
                TextColumn::make('source')->label('Recorded from'),
                TextColumn::make('wording')->placeholder('-')->limit(60)->tooltip(fn (ConsentRecord $record): ?string => $record->wording),
                TextColumn::make('evidence')
                    ->state(fn (ConsentRecord $record): ?string => $record->evidence === null ? null : collect($record->evidence)
                        ->map(fn (mixed $value, string $key): string => str($key)->headline().': '.(is_scalar($value) ? (string) $value : json_encode($value)))
                        ->implode('; '))
                    ->placeholder('-')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('recordedBy.name')->label('By')->placeholder('-'),
                TextColumn::make('lead.reference')->label('Lead')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
            ]);
    }
}
