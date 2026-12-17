<?php

namespace App\Filament\Resources\SeoAudits\RelationManagers;

use App\Models\SeoAuditPage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every page the audit checked, with its issues.
 */
class PagesRelationManager extends RelationManager
{
    protected static string $relationship = 'pages';

    protected static ?string $title = 'Pages';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('issues_count', 'desc')
            ->columns([
                TextColumn::make('url')->searchable()->wrap()->description(fn (SeoAuditPage $record): ?string => $record->title)
                    ->url(fn (SeoAuditPage $record): string => $record->url, shouldOpenInNewTab: true),
                TextColumn::make('status_code')->label('HTTP')->badge()->color(fn (?int $state): string => match (true) {
                    $state === null || $state >= 400 => 'danger',
                    $state >= 300 => 'warning',
                    default => 'success',
                })->placeholder('—'),
                TextColumn::make('issues')
                    ->label('Issues')
                    ->state(fn (SeoAuditPage $record): array => array_map(fn (array $issue): string => $issue['message'], (array) $record->issues))
                    ->listWithLineBreaks()
                    ->bulleted()
                    ->placeholder('None'),
                TextColumn::make('structured_data_types')->label('Structured data')->badge()->placeholder('None')->toggleable(),
                TextColumn::make('internal_links')->label('Links to pages')->state(fn (SeoAuditPage $record): int => count((array) $record->internal_links))->numeric()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('word_count')->label('Words')->numeric()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('response_ms')->label('Answer (ms)')->numeric()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('with_issues')->label('With issues')->query(fn (Builder $query): Builder => $query->where('issues_count', '>', 0))->default(),
            ]);
    }
}
