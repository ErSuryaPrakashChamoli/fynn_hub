<?php

namespace App\Filament\Resources\Deliverables\Schemas;

use App\Filament\Resources\ServiceAgreements\ServiceAgreementResource;
use App\Models\Deliverable;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class DeliverableInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Work')
                    ->schema([
                        TextEntry::make('title')->columnSpanFull(),
                        TextEntry::make('kind'),
                        TextEntry::make('workspace.name')->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace'),
                        TextEntry::make('agreement.name')
                            ->label('Agreement')
                            ->placeholder('Extra work')
                            ->url(fn (Deliverable $record): ?string => $record->agreement !== null && ServiceAgreementResource::canAccess() ? ServiceAgreementResource::getUrl('view', ['record' => $record->agreement]) : null),
                        TextEntry::make('period_start')->label('Month')->date('M Y'),
                        TextEntry::make('description')->placeholder('—')->columnSpanFull()
                            ->formatStateUsing(fn (string $state): string => nl2br(e($state)))
                            ->html(),
                        TextEntry::make('last_feedback')
                            ->label('Latest change request')
                            ->visible(fn (Deliverable $record): bool => filled($record->last_feedback))
                            ->formatStateUsing(fn (string $state): string => nl2br(e($state)))
                            ->html()
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpan(2),
                Section::make('Progress')
                    ->schema([
                        TextEntry::make('status')->badge(),
                        TextEntry::make('assignee.name')->label('Assigned to')->placeholder('Not assigned'),
                        TextEntry::make('due_on')->label('Due')->date('d M Y')->placeholder('—')
                            ->color(fn (Deliverable $record): ?string => $record->isOverdue() ? 'danger' : null),
                        TextEntry::make('revision_count')->label('Revisions')
                            ->helperText(fn (Deliverable $record): ?string => $record->agreement?->revision_limit === null ? null : $record->agreement->revision_limit.' included'),
                        TextEntry::make('completed_at')->label('Sent for approval')->dateTime('d M Y, H:i')->placeholder('—'),
                        TextEntry::make('approved_at')->label('Approved')->dateTime('d M Y, H:i')->placeholder('—')
                            ->helperText(fn (Deliverable $record): ?string => $record->approvedBy?->name),
                        TextEntry::make('published_at')->label('Published')->dateTime('d M Y, H:i')->placeholder('—')
                            ->url(fn (Deliverable $record): ?string => $record->published_url, shouldOpenInNewTab: true),
                        TextEntry::make('cancel_reason')->label('Cancelled because')->visible(fn (Deliverable $record): bool => $record->cancelled_at !== null),
                    ])
                    ->columnSpan(1),
            ])
            ->columns(3);
    }
}
