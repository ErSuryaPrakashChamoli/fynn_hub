<?php

namespace App\Filament\Resources\Projects\Schemas;

use App\Models\Project;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ProjectInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make()
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('manager.name')->label('Project manager')->placeholder('—'),
                        TextEntry::make('progress')
                            ->state(fn (Project $record): string => ($record->progress() ?? 0).' %')
                            ->helperText('Tasks done, cancelled ones left out'),
                        TextEntry::make('starts_on')->label('Starts on')->date('d M Y')->placeholder('—'),
                        TextEntry::make('due_on')->label('Due on')->date('d M Y')->placeholder('—')
                            ->color(fn (Project $record): ?string => $record->isOverdue() ? 'danger' : null),
                        TextEntry::make('budget')->money(fn (Project $record): string => $record->currency ?? 'INR')->placeholder('—'),
                        TextEntry::make('completed_at')->label('Completed')->dateTime('d M Y')->placeholder('—'),
                        TextEntry::make('description')->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpanFull(),
            ]);
    }
}
