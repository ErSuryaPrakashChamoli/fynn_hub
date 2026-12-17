<?php

namespace App\Filament\Resources\Projects\Tables;

use App\Enums\ProjectStatus;
use App\Filament\Resources\ClientRequests\ClientRequestResource;
use App\Models\Project;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProjectsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['workspace', 'manager']))
            ->defaultSort('due_on')
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')->sortable(),
                TextColumn::make('status')->badge()->sortable(),
                TextColumn::make('manager.name')->label('Manager')->placeholder('—'),
                TextColumn::make('due_on')->label('Due')->date('d M Y')->sortable()->placeholder('—')
                    ->color(fn (Project $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('progress')
                    ->state(fn (Project $record): string => $record->progress() === null ? '—' : $record->progress().' %'),
            ])
            ->filters([
                SelectFilter::make('status')->options(ProjectStatus::class),
                SelectFilter::make('workspace_id')
                    ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                    ->options(fn (): array => ClientRequestResource::workspaceOptions()),
                Filter::make('overdue')->label('Overdue')->toggle()->query(fn (Builder $query): Builder => $query->overdue()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
