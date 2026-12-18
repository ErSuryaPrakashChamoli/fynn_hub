<?php

namespace App\Filament\Resources\Prospects\Schemas;

use App\Filament\Resources\Workspaces\WorkspaceResource;
use App\Models\Prospect;
use App\Services\Finance\BillingProfile;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ProspectInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Prospect')
                    ->schema([
                        TextEntry::make('company_name')->label('Company'),
                        TextEntry::make('industry')->placeholder('—'),
                        TextEntry::make('website_url')->label('Website')->placeholder('—')->url(fn (Prospect $record): ?string => $record->website_url, shouldOpenInNewTab: true),
                        TextEntry::make('source'),
                        TextEntry::make('contact_name')->label('Contact')->placeholder('—')
                            ->helperText(fn (Prospect $record): ?string => $record->contact_designation),
                        TextEntry::make('contact_email')->label('Email')->placeholder('—')->copyable(),
                        TextEntry::make('contact_phone')->label('Phone')->placeholder('—')->copyable(),
                        TextEntry::make('services_of_interest')->label('Services of interest')->badge()->placeholder('—'),
                        TextEntry::make('notes')->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpan(2),
                Section::make('Pipeline')
                    ->schema([
                        TextEntry::make('stage')->badge(),
                        TextEntry::make('owner.name')->label('Owner')->placeholder('—'),
                        TextEntry::make('estimated_monthly_value')->label('Expected monthly fee')->money(BillingProfile::currentCurrency())->placeholder('—'),
                        TextEntry::make('weighted')->label('Weighted value')->state(fn (Prospect $record): float => $record->weightedValue())->money(BillingProfile::currentCurrency())
                            ->helperText(fn (Prospect $record): string => $record->stage->probability().'% chance at this stage'),
                        TextEntry::make('next_follow_up_at')->label('Next follow-up')->dateTime('d M Y, H:i')->placeholder('—')
                            ->color(fn (Prospect $record): ?string => $record->isFollowUpDue() ? 'danger' : null),
                        TextEntry::make('expected_close_on')->label('Expected to close')->date('d M Y')->placeholder('—'),
                        TextEntry::make('lost_reason')->label('Lost because')->visible(fn (Prospect $record): bool => $record->lost_reason !== null)
                            ->helperText(fn (Prospect $record): ?string => $record->lost_note),
                        TextEntry::make('workspace.name')
                            ->label('Client')
                            ->visible(fn (Prospect $record): bool => $record->workspace_id !== null)
                            ->url(fn (Prospect $record): ?string => $record->workspace === null ? null : WorkspaceResource::getUrl('view', ['record' => $record->workspace])),
                    ])
                    ->columnSpan(1),
            ])
            ->columns(3);
    }
}
