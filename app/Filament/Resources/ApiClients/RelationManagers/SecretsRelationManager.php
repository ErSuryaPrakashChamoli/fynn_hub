<?php

namespace App\Filament\Resources\ApiClients\RelationManagers;

use App\Models\ApiClient;
use App\Models\ApiClientSecret;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Signing secrets by their last four characters only.
 */
class SecretsRelationManager extends RelationManager
{
    protected static string $relationship = 'secrets';

    protected static ?string $title = 'Signing secrets';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        /** @var ApiClient $ownerRecord */
        return $ownerRecord->kind->signsRequests() && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('hint')->label('Ends with')->formatStateUsing(fn (string $state): string => '…'.$state)->fontFamily('mono'),
                TextColumn::make('state')
                    ->state(fn (ApiClientSecret $record): string => $record->isActive() ? ($record->expires_at === null ? 'Current' : 'Expiring') : 'Expired')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Current' => 'success',
                        'Expiring' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('created_at')->label('Created')->dateTime('d M Y, H:i'),
                TextColumn::make('expires_at')->label('Expires')->dateTime('d M Y, H:i')->placeholder('-'),
                TextColumn::make('last_used_at')->label('Last used')->since()->placeholder('Never'),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
