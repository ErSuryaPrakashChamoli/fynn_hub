<?php

namespace App\Filament\Resources\ClientRequests\Schemas;

use App\Models\ClientRequest;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ClientRequestInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Request')
                    ->schema([
                        TextEntry::make('description')->hiddenLabel()->columnSpanFull()
                            ->formatStateUsing(fn (string $state): string => nl2br(e($state)))
                            ->html(),
                    ])
                    ->columnSpan(2),
                Section::make('Details')
                    ->schema([
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('category'),
                        TextEntry::make('priority')->badge(),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('raisedBy.name')->label('Raised by')->placeholder('—')
                            ->helperText(fn (ClientRequest $record): string => $record->created_at->format('d M Y, H:i')),
                        TextEntry::make('assignee.name')->label('Assigned to')->placeholder('Not assigned yet'),
                        TextEntry::make('due_at')->label('Due')->dateTime('d M Y, H:i')->placeholder('—')
                            ->color(fn (ClientRequest $record): ?string => $record->isOverdue() ? 'danger' : null),
                        TextEntry::make('respond_by_at')->label('Respond by')->dateTime('d M Y, H:i')->placeholder('No agreed response time')
                            ->color(fn (ClientRequest $record): ?string => $record->isResponseOverdue() ? 'danger' : null),
                        TextEntry::make('first_response_at')->label('First response')->dateTime('d M Y, H:i')->placeholder('—'),
                        TextEntry::make('resolved_at')->label('Resolved')->dateTime('d M Y, H:i')->placeholder('—'),
                        TextEntry::make('escalated_at')->label('Escalated')->dateTime('d M Y, H:i')
                            ->visible(fn (ClientRequest $record): bool => $record->escalated_at !== null)
                            ->helperText(fn (ClientRequest $record): ?string => $record->escalation_reason)
                            ->color('danger'),
                    ])
                    ->columnSpan(1),
            ])
            ->columns(3);
    }
}
