<?php

namespace App\Filament\Resources\ContentItems\RelationManagers;

use App\Models\Asset;
use App\Models\ContentVersion;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every version submitted for review, unchanged.
 */
class VersionsRelationManager extends RelationManager
{
    protected static string $relationship = 'versions';

    protected static ?string $title = 'Versions';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('author'))
            ->defaultSort('number', 'desc')
            ->columns([
                TextColumn::make('number')->label('Version'),
                TextColumn::make('notes')->label('What changed')->placeholder('—')->wrap(),
                TextColumn::make('asset_ids')->label('Assets')->state(fn (ContentVersion $record): int => count($record->asset_ids ?? [])),
                TextColumn::make('author.name')->label('By')->placeholder('—'),
                TextColumn::make('created_at')->label('Submitted')->dateTime('d M Y, H:i'),
            ])
            ->recordActions([
                Action::make('show')
                    ->label('Show')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn (ContentVersion $record): string => "Version {$record->number}")
                    ->modalSubmitAction(false)
                    ->schema([
                        TextEntry::make('body')
                            ->label('Copy')
                            ->state(fn (ContentVersion $record): ?string => $record->body)
                            ->placeholder('—')
                            ->formatStateUsing(fn (string $state): string => nl2br(e($state)))
                            ->html(),
                        TextEntry::make('assets')
                            ->state(fn (ContentVersion $record): array => Asset::query()->whereKey($record->asset_ids ?? [])->pluck('title')->all())
                            ->badge()
                            ->color('gray')
                            ->placeholder('None'),
                    ]),
            ]);
    }
}
