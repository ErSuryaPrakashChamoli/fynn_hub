<?php

namespace App\Filament\Resources\SeoProjects\RelationManagers;

use App\Filament\Resources\SeoAudits\SeoAuditResource;
use App\Models\SeoAudit;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The site's audits, newest first.
 */
class AuditsRelationManager extends RelationManager
{
    protected static string $relationship = 'audits';

    protected static ?string $title = 'Site audits';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (SeoAudit $record): string => SeoAuditResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('created_at')->label('Started')->dateTime('d M Y, H:i'),
                TextColumn::make('status')->badge(),
                TextColumn::make('pages_checked')->label('Pages')->numeric(),
                TextColumn::make('issues_count')->label('Issues')->numeric(),
                TextColumn::make('score')->suffix(' / 100')->placeholder('—'),
            ]);
    }
}
