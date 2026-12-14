<?php

namespace App\Filament\Resources\Workspaces\Schemas;

use App\Filament\Resources\Prospects\ProspectResource;
use App\Models\Workspace;
use App\Services\Clients\ClientOnboarding;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * The client profile: identity, billing, account manager and progress.
 */
class WorkspaceInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Profile')
                    ->schema([
                        TextEntry::make('name'),
                        TextEntry::make('legal_name')->label('Legal name')->placeholder('—'),
                        TextEntry::make('tax_id')->label('GSTIN / tax ID')->placeholder('—'),
                        TextEntry::make('industry')->placeholder('—'),
                        TextEntry::make('website_url')->label('Website')->placeholder('—')->url(fn (Workspace $record): ?string => $record->website_url, shouldOpenInNewTab: true),
                        TextEntry::make('accountManager.name')->label('Account manager')->placeholder('Not assigned'),
                        TextEntry::make('billing_address')->label('Billing address')->placeholder('—')->columnSpan(2),
                        TextEntry::make('notes')->placeholder('—')->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->columnSpan(2),
                Section::make('Relationship')
                    ->schema([
                        TextEntry::make('status')->badge()->color(fn (string $state): string => $state === 'active' ? 'success' : 'gray'),
                        TextEntry::make('client_since')->label('Client since')->date('d M Y')->placeholder('—'),
                        TextEntry::make('onboarding')
                            ->state(fn (Workspace $record): string => self::onboarding($record)),
                        TextEntry::make('prospect.company_name')
                            ->label('Won from prospect')
                            ->placeholder('—')
                            ->url(fn (Workspace $record): ?string => $record->prospect !== null && ProspectResource::canView($record->prospect) ? ProspectResource::getUrl('view', ['record' => $record->prospect]) : null),
                        TextEntry::make('open_requests')
                            ->label('Open requests')
                            ->state(fn (Workspace $record): int => $record->requests()->open()->count()),
                    ])
                    ->columnSpan(1),
            ])
            ->columns(3);
    }

    private static function onboarding(Workspace $workspace): string
    {
        if ($workspace->onboarding_completed_at !== null) {
            return 'Complete since '.$workspace->onboarding_completed_at->format('d M Y');
        }

        ['done' => $done, 'total' => $total] = app(ClientOnboarding::class)->progress($workspace);

        return $total === 0 ? 'No checklist' : "{$done} of {$total} tasks done";
    }
}
