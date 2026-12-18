<?php

namespace App\Filament\Resources\ServiceAgreements\Schemas;

use App\Enums\DeliverableKind;
use App\Filament\Resources\Workspaces\WorkspaceResource;
use App\Models\ServiceAgreement;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Number;

class ServiceAgreementInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Agreement')
                    ->schema([
                        TextEntry::make('workspace.name')
                            ->label(fn (): string => TenantContext::organization()?->operating_mode?->workspaceLabel() ?? 'Workspace')
                            ->url(fn (ServiceAgreement $record): ?string => WorkspaceResource::canView($record->workspace) ? WorkspaceResource::getUrl('view', ['record' => $record->workspace]) : null),
                        TextEntry::make('service.name')->label('Service'),
                        TextEntry::make('package_name')->label('Package')->placeholder('—'),
                        TextEntry::make('status')->badge(),
                        TextEntry::make('starts_on')->label('From')->date('d M Y'),
                        TextEntry::make('ends_on')->label('Until')->date('d M Y')->placeholder('Ongoing'),
                        TextEntry::make('monthly_fee')->label('Monthly fee')->money(fn (ServiceAgreement $record): string => $record->currency)->placeholder('—'),
                        TextEntry::make('contract.title')->label('Signed contract')->placeholder('None recorded'),
                        TextEntry::make('commitments')
                            ->label('Monthly deliverables')
                            ->state(fn (ServiceAgreement $record): array => collect($record->committedQuantities())
                                ->map(fn (int $quantity, string $kind): string => $quantity.' × '.(DeliverableKind::tryFrom($kind)?->getLabel() ?? $kind))
                                ->values()
                                ->all())
                            ->badge()
                            ->placeholder('None')
                            ->columnSpanFull(),
                    ])
                    ->columns(4)
                    ->columnSpan(2),
                Section::make('Terms')
                    ->schema([
                        TextEntry::make('reporting_frequency')->label('Reporting'),
                        TextEntry::make('response_hours')->label('Response within')->suffix(' hours')->placeholder('—'),
                        TextEntry::make('turnaround_days')->label('Turnaround')->suffix(' working days')->placeholder('—'),
                        TextEntry::make('revision_limit')->label('Revisions included')->placeholder('Not limited'),
                        TextEntry::make('additional_charges')
                            ->label('Additional charges')
                            ->state(fn (ServiceAgreement $record): array => collect($record->additional_charges ?? [])
                                ->map(fn (array $charge): string => ($charge['description'] ?? '').': '.Number::currency((float) ($charge['amount'] ?? 0), $record->currency, precision: 0))
                                ->all())
                            ->listWithLineBreaks()
                            ->placeholder('None'),
                        TextEntry::make('team')
                            ->state(fn (ServiceAgreement $record): array => self::team($record))
                            ->listWithLineBreaks()
                            ->placeholder('Not set'),
                        TextEntry::make('exclusions')->placeholder('—'),
                    ])
                    ->columnSpan(1),
            ])
            ->columns(3);
    }

    /**
     * @return list<string>
     */
    private static function team(ServiceAgreement $agreement): array
    {
        $members = collect($agreement->team ?? []);
        $names = User::query()->whereKey($members->pluck('user_id')->filter()->all())->pluck('name', 'id');

        return $members
            ->map(fn (array $member): string => trim(($names[$member['user_id'] ?? 0] ?? 'Former member')
                .(filled($member['role'] ?? null) ? ', '.$member['role'] : '')
                .(filled($member['hours_per_month'] ?? null) ? ' ('.$member['hours_per_month'].' h/month)' : '')))
            ->values()
            ->all();
    }
}
