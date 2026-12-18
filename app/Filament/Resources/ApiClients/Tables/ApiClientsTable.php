<?php

namespace App\Filament\Resources\ApiClients\Tables;

use App\Enums\ApiClientKind;
use App\Models\ApiClient;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ApiClientsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['source', 'workspace']))
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('kind')->badge(),
                TextColumn::make('source.name')->label('Source')->placeholder('-'),
                TextColumn::make('workspace.name')->label('Limited to')->placeholder('-'),
                TextColumn::make('key_prefix')->label('Key starts with')->fontFamily('mono'),
                IconColumn::make('require_signature')->label('Signed')->boolean(),
                TextColumn::make('status')
                    ->state(fn (ApiClient $record): string => $record->isUsable() ? 'Active' : ($record->revoked_at !== null ? 'Revoked' : 'Disabled'))
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'danger'),
                TextColumn::make('last_used_at')->label('Last used')->since()->sortable()->placeholder('Never'),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('kind')->options(ApiClientKind::class),
                TernaryFilter::make('revoked_at')->label('Revoked')->nullable(),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->visible(fn (ApiClient $record): bool => $record->revoked_at === null),
            ]);
    }
}
